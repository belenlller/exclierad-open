<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Support\CieCatalogLoader;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Carga o actualiza un catálogo oficial de diagnósticos (CIE-10 o CIE-11) desde un CSV de dos columnas,
 * `codigo,descripcion`, que la instalación obtiene de la fuente oficial de su autoridad sanitaria o de la
 * OMS/OPS, según su licencia. El CIE-10 no viene en el repositorio. Idempotente: inserta lo nuevo y
 * actualiza descripciones; con --reemplazar borra antes los códigos oficiales de ese tipo. Nunca toca
 * los diagnósticos PERSONAL de los médicos. Un archivo sin renglones válidos no cambia nada.
 */
class CargarCie extends Command
{
    protected $signature = 'catalogos:cargar-cie
        {tipo : CIE10 o CIE11}
        {archivo : CSV con dos columnas: código y descripción (UTF-8; el encabezado es opcional)}
        {--reemplazar : Borra antes los códigos oficiales de ese tipo (los diagnósticos personales se conservan)}';

    protected $description = 'Carga o actualiza el catálogo CIE-10 o CIE-11 desde un CSV código,descripción';

    public const ACTION = 'CATALOGO_CIE_CARGADO';

    public function handle(): int
    {
        $type = CieCatalogLoader::normalizeType((string) $this->argument('tipo'));
        if ($type === null) {
            $this->error('El tipo debe ser CIE10 o CIE11.');

            return self::FAILURE;
        }
        $file = (string) $this->argument('archivo');
        if (! is_file($file) || ! is_readable($file)) {
            $this->error("No se puede leer {$file}.");

            return self::FAILURE;
        }

        try {
            ['rows' => $rows, 'skipped' => $skipped] = CieCatalogLoader::read($file);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if ($rows === []) {
            $this->error("El archivo no trae renglones válidos (código y descripción); no se cambió nada. Renglones omitidos: {$skipped}.");

            return self::FAILURE;
        }

        $stats = CieCatalogLoader::load($type, $rows, (bool) $this->option('reemplazar'));

        $this->info("{$type}: {$stats['nuevos']} nuevos, {$stats['actualizados']} actualizados, {$stats['sin_cambio']} sin cambio"
            .($this->option('reemplazar') ? ", {$stats['borrados']} borrados antes de cargar" : '')
            ."; {$skipped} renglones omitidos.");

        AuditLog::create([
            'action' => self::ACTION,
            'description' => "Catálogo {$type} cargado desde CSV (".count($rows).' códigos).',
            'new_values' => $stats + ['tipo' => $type, 'omitidos' => $skipped, 'archivo' => basename($file)],
        ]);

        return self::SUCCESS;
    }
}

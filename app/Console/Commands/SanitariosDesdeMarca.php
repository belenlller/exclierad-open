<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Support\Brand;
use Illuminate\Console\Command;

/**
 * BX-23: un solo origen de los datos sanitarios. La licencia y el responsable sanitario de la Matriz venían
 * de la marca (BRAND_* de infra/deploy/marca-<instancia>.env) mientras Configuración › Empresa › Datos
 * sanitarios mostraba la Matriz «Sin capturar», y así nunca le saltaba el aviso de vencimiento.
 *
 * Pasa esos datos a la fila de la sede principal (is_main) solo si la fila no tiene datos sanitarios propios
 * (van en bloque, como en BranchBrand). Idempotente: lo capturado nunca se pisa y correrlo dos veces no
 * cambia nada. Las vigencias quedan sin fecha para que el Admin las capture. Lo corre una migración al
 * desplegar; se puede volver a correr a mano. Queda en audit_log (SANITARIOS_DESDE_MARCA).
 */
class SanitariosDesdeMarca extends Command
{
    protected $signature = 'rad:sanitarios-desde-marca {--dry-run : Muestra lo que haría sin escribir nada}';

    protected $description = 'Copia la licencia y el responsable sanitario de la marca a la sede principal cuando su fila está vacía';

    public const ACTION = 'SANITARIOS_DESDE_MARCA';

    public function handle(): int
    {
        $main = Branch::query()->where('is_main', true)->orderBy('id')->first();
        if (! $main) {
            $this->info('Sin sede principal: nada que hacer.');

            return self::SUCCESS;
        }
        if ($main->hasOwnSanitaryData()) {
            $this->info("La sede «{$main->name}» ya tiene datos sanitarios capturados: no se tocan.");

            return self::SUCCESS;
        }

        $brand = Brand::all();
        $values = [];
        foreach (array_keys(Branch::SANITARY_FIELDS) as $field) {
            $value = trim((string) ($brand[$field] ?? ''));
            if ($value !== '') {
                $values[$field] = $value;
            }
        }
        if (! isset($values['sanitary_license']) && ! isset($values['sanitary_responsible'])) {
            $this->info('La marca no trae licencia ni responsable sanitario: nada que copiar.');

            return self::SUCCESS;
        }
        if (isset($values['sanitary_license']) && trim((string) $main->sanitary_license_kind) === '') {
            $values['sanitary_license_kind'] = 'licencia'; // la marca la imprime como «Licencia sanitaria»
        }

        foreach ($values as $field => $value) {
            $this->line("  {$field}: {$value}");
        }
        if ($this->option('dry-run')) {
            $this->info("Simulación (--dry-run): se copiarían a «{$main->name}» ".count($values).' datos.');

            return self::SUCCESS;
        }

        $before = $main->only(array_keys($values));
        $main->fill($values)->save();
        AuditLog::create([
            'user_id' => null,
            'action' => self::ACTION,
            'description' => "Datos sanitarios de la marca copiados a la sede principal: {$main->name}",
            'model_type' => Branch::class,
            'model_id' => $main->id,
            'old_values' => $before,
            'new_values' => $values,
            'ip_address' => null,
            'user_agent' => 'artisan rad:sanitarios-desde-marca',
        ]);
        $this->info("Copiados a «{$main->name}» ".count($values).' datos. Falta capturar las vigencias en Configuración › Empresa.');

        return self::SUCCESS;
    }
}

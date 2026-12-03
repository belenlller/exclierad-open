<?php

namespace App\Console\Commands;

use App\Models\MediaImport;
use App\Support\UsageLimits;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Limpia las importaciones de medios que nadie envió ni descartó (revisión de seguridad 2.0, B2): pasadas las horas
 * de `medios.quota.import_hours` (las cuentas del demo público, las de `demo.publico_limites`) se borran sus
 * archivos y la importación queda con error. La fila se conserva (bitácora). Para un LaunchDaemon cada 15 minutos
 * (docs/launchd/com.INSTANCIA.medios-limpiar.plist); también lo programa routes/console.php.
 */
class MediosLimpiar extends Command
{
    protected $signature = 'rad:medios-limpiar
        {--horas= : Horas para todas las cuentas (por omisión, las de la cuota de cada persona)}';

    protected $description = 'Borra los archivos de las importaciones de medios que se abandonaron';

    public function handle(): int
    {
        $forced = $this->option('horas') !== null ? max(0, (int) $this->option('horas')) : null;
        $hoursByUser = [];
        $disk = Storage::disk('local');
        $cleaned = 0;
        $expired = 0;

        // Abiertas, y con error que aún tengan bytes (las ya limpias quedan en 0 y no se vuelven a revisar).
        MediaImport::query()
            ->where(fn ($q) => $q->whereIn('status', MediaImport::OPEN)
                ->orWhere(fn ($w) => $w->where('status', MediaImport::FAILED)->where('bytes', '>', 0)))
            ->orderBy('id')
            ->each(function (MediaImport $import) use ($forced, &$hoursByUser, $disk, &$cleaned, &$expired) {
                $hours = $forced ?? ($hoursByUser[(int) $import->uploaded_by] ??= UsageLimits::forUserId($import->uploaded_by)->importHours);
                if ($import->updated_at !== null && $import->updated_at->gt(now()->subHours($hours))) {
                    return;
                }
                if ($disk->exists($import->workDir())) {
                    $disk->deleteDirectory($import->workDir());
                    $cleaned++;
                }
                if ($import->status !== MediaImport::FAILED || (int) $import->bytes !== 0) {
                    $import->forceFill([
                        'status' => MediaImport::FAILED,
                        'bytes' => 0,
                        'error' => $import->status === MediaImport::FAILED ? $import->error : 'Caducó sin enviarse; sus archivos se borraron.',
                    ])->save();
                    $expired++;
                }
            });

        $this->line("limpiadas={$cleaned} caducadas={$expired}");

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\UserSignature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * MF-01: copia al disco privado las firmas digitalizadas que siguen en el disco público (las
 * subidas antes de este cambio) y actualiza `users.signature_path`.
 * No borra el original del disco público: eso se decide aparte. La salida son conteos.
 */
class FirmasPrivadas extends Command
{
    protected $signature = 'rad:firmas-privadas {--dry-run : Solo cuenta; no copia ni escribe nada}';

    protected $description = 'Copia al disco privado las firmas digitalizadas que siguen en el disco público';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $public = Storage::disk(UserSignature::LEGACY_DISK);
        $private = Storage::disk(UserSignature::DISK);
        $stats = ['con_firma' => 0, 'ya_privadas' => 0, 'publicas' => 0, 'sin_archivo' => 0, 'copiadas' => 0];

        User::whereNotNull('signature_path')->orderBy('id')->each(function (User $user) use ($dryRun, $public, $private, &$stats) {
            $stats['con_firma']++;
            $path = $user->signature_path;
            if ($private->exists($path)) {
                $stats['ya_privadas']++;

                return;
            }
            if (! $public->exists($path)) {
                $stats['sin_archivo']++;

                return;
            }
            $stats['publicas']++;
            if ($dryRun) {
                return;
            }
            $private->put($path, $public->get($path));
            if ($private->exists($path)) {
                $stats['copiadas']++;
            }
        });

        $this->info(($dryRun ? 'Simulación (--dry-run): no se copia nada. ' : '').'Firmas digitalizadas:');
        $this->table(['Firmas (MF-01)', ''], [
            ['Cuentas con firma', $stats['con_firma']],
            ['Ya en el disco privado', $stats['ya_privadas']],
            ['En el disco público', $stats['publicas']],
            [$dryRun ? 'Se copiarían al privado' : 'Copiadas al privado', $dryRun ? $stats['publicas'] : $stats['copiadas']],
            ['Sin archivo en ningún disco', $stats['sin_archivo']],
        ]);
        if (! $dryRun && $stats['copiadas'] > 0) {
            $this->warn('Los originales siguen en el disco público; retirarlos es una decisión aparte.');
            AuditLog::create([
                'action' => 'USER_SIGNATURES_TO_PRIVATE',
                'description' => "Firmas digitalizadas copiadas al disco privado: {$stats['copiadas']}.",
                'new_values' => $stats,
                'user_agent' => 'artisan',
            ]);
        }

        return self::SUCCESS;
    }
}

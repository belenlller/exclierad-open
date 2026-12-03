<?php

namespace App\Console\Commands;

use App\Domain\Ldap\DirectoryUnavailable;
use App\Domain\Ldap\DirectoryUserSync;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Sincroniza las cuentas del directorio LDAP o AD (docs/LDAP.md): actualiza nombre, correo, rol y
 * unidad por el mapeo de grupos y desactiva a quien el directorio dio de baja o dejó sin grupo
 * mapeado. Con --import da de alta a quien está en un grupo mapeado y aún no tiene cuenta. Las cuentas
 * locales no se tocan. Lee todo antes de escribir: si el directorio falla, no cambia nada.
 */
class LdapSync extends Command
{
    protected $signature = 'ldap:sync
        {--import : Da de alta a las personas de grupos mapeados que aún no tienen cuenta}
        {--dry-run : Muestra lo que haría sin cambiar nada}
        {--force : Aplica aunque desactive más cuentas que el tope LDAP_SYNC_MAX_DISABLE_RATIO}';

    protected $description = 'Sincroniza las cuentas del directorio LDAP o Active Directory';

    public function handle(): int
    {
        if (! DirectoryUserSync::enabled()) {
            $this->warn('El directorio LDAP está apagado (LDAP_ENABLED=false). Nada que hacer.');

            return self::SUCCESS;
        }

        try {
            $stats = app(DirectoryUserSync::class)->sync(
                import: (bool) $this->option('import'),
                dryRun: (bool) $this->option('dry-run'),
                force: (bool) $this->option('force'),
            );
        } catch (DirectoryUnavailable|RuntimeException $e) {
            $this->error('Sin cambios: '.$e->getMessage());

            return self::FAILURE;
        }

        foreach ($stats['plan'] as $line) {
            $this->line('  '.$line);
        }
        $this->info(sprintf(
            '%sActualizadas: %d · Desactivadas: %d · Altas: %d · Sin cambio: %d · Conflictos: %d',
            $stats['dry_run'] ? '[simulación] ' : '',
            $stats['updated'], $stats['disabled'], $stats['created'], $stats['unchanged'], $stats['conflicts'],
        ));

        return self::SUCCESS;
    }
}

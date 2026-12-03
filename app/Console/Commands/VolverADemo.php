<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Support\DemoAccess;
use Illuminate\Console\Command;

/**
 * Devuelve una base EN VIVO a modo demostración (apaga `clinic_live`).
 *
 * Desde la pantalla es de un solo sentido: volver a demostración reactiva las cuentas demo y sus
 * accesos rápidos, y sobre datos reales eso expone PHI.
 * Por eso solo existe aquí, por consola, con `--confirmo` y registro en audit_log.
 */
class VolverADemo extends Command
{
    protected $signature = 'exclierad:volver-a-demo {--confirmo : Confirma que la base NO tiene datos reales de pacientes}';

    protected $description = 'Apaga clinic_live (base en vivo → demostración). Solo para bases sin datos reales.';

    public function handle(): int
    {
        if (! DemoAccess::clinicLive()) {
            $this->info('La base ya está en modo demostración. Nada que hacer.');

            return self::SUCCESS;
        }

        if (! $this->option('confirmo')) {
            $this->error('Esto reactiva las cuentas demo y sus accesos rápidos. Si la base tiene datos reales, NO lo hagas.');
            $this->line('Si estás seguro de que no hay datos reales, repite con --confirmo.');

            return self::FAILURE;
        }

        Setting::set(DemoAccess::CLINIC_LIVE, false);

        AuditLog::create([
            'user_id' => null,
            'action' => 'SETTINGS_DEMO_MODE',
            'description' => 'Base devuelta a modo DEMOSTRACIÓN por consola (exclierad:volver-a-demo --confirmo).',
            'old_values' => ['clinic_live' => true],
            'new_values' => ['clinic_live' => false],
            'ip_address' => null,
            'user_agent' => 'artisan',
        ]);

        $this->info('Base devuelta a modo demostración: las cuentas demo vuelven a entrar.');

        return self::SUCCESS;
    }
}

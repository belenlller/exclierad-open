<?php

namespace App\Console\Commands;

use App\Domain\Informes\ReferrerStatusEmails;
use Illuminate\Console\Command;

/** Envía los avisos de estatus a los médicos remitentes (matriz 2, renglón 33). Sin encender, no hace nada. */
class ReferrerStatusEmailsCommand extends Command
{
    protected $signature = 'informes:avisos-remitentes {--dry-run : Solo cuenta, no envía}';

    protected $description = 'Correo con el estatus de sus estudios a cada médico remitente (apagado por omisión).';

    public function handle(): int
    {
        if (! ReferrerStatusEmails::enabled()) {
            $this->info('Avisos al médico remitente apagados: no se envía nada.');

            return self::SUCCESS;
        }
        [$doctors, $rows] = ReferrerStatusEmails::send((bool) $this->option('dry-run'));
        $this->info(($this->option('dry-run') ? 'Por enviar' : 'Enviados').": {$doctors} médicos, {$rows} estudios.");

        return self::SUCCESS;
    }
}

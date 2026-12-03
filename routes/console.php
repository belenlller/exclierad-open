<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Hospital RIS: marca estudios aprobados sin entregar > 3 días hábiles como "Retraso".
// NOTA: en Cloud Run no hay cron persistente; este schedule corre cuando `schedule:run` se dispara
// (Cloud Scheduler → endpoint/job). El comando también puede correrse a mano: `artisan studies:flag-overdue`.
Schedule::command('studies:flag-overdue')->dailyAt('07:00')->timezone('America/Mexico_City');

// Caja (feat/caja): cierre automático de los cortes del día a las 23:59. Idempotente; también se
// dispara por POST /tasks/close-cash-cuts (Cloud Scheduler) o a mano: `artisan caja:cerrar-cortes`.
Schedule::command('caja:cerrar-cortes')->dailyAt('23:59')->timezone('America/Mexico_City');

// PACS: liga los estudios nuevos o cambiados de Orthanc con los de la app cada 5 minutos (idempotente).
// En el servidor no hay `schedule:run` permanente: lo dispara su LaunchDaemon (docs/PACS_LIGADO.md).
Schedule::command('rad:pacs-ligar')->everyFiveMinutes()->withoutOverlapping(30)
    ->when(fn () => ! empty(config('services.pacs.password')));

// HL7 v2.x (docs/HL7.md): manda la cola de salida (ORU/ORM) cada minuto; sin HL7_ENABLED no hace nada.
Schedule::command('hl7:enviar')->everyMinute()->withoutOverlapping(10)->when(fn () => (bool) config('hl7.enabled'));

// HL7: retención de la bitácora (revisión de seguridad 2.0, I7). Vacía el texto de los mensajes viejos.
Schedule::command('hl7:depurar')->dailyAt('03:30')->timezone('America/Mexico_City')->withoutOverlapping(60);

// Directorio LDAP o AD (docs/LDAP.md): baja, rol y unidad de las cuentas del directorio cada hora.
// Solo corre con LDAP_ENABLED; no da altas (eso es `ldap:sync --import`, a mano).
Schedule::command('ldap:sync')->hourly()->withoutOverlapping(30)
    ->when(fn () => (bool) config('ldap.enabled') && (bool) config('ldap.sync_hourly'));

// Medios (revisión de seguridad 2.0, B2): importaciones abandonadas y discos (cola, robot, ISO caducadas). En el
// servidor no hay `schedule:run`: cada uno lleva su LaunchDaemon (docs/launchd/com.INSTANCIA.medios-limpiar.plist
// y com.INSTANCIA.discos.plist).
Schedule::command('rad:medios-limpiar')->everyFifteenMinutes()->withoutOverlapping(30);
Schedule::command('rad:discos --limpiar')->everyMinute()->withoutOverlapping(120);

// Matriz 2, renglón 33: avisos de estatus al médico remitente; sin encender en Informes, no hace nada.
Schedule::command('informes:avisos-remitentes')->hourly()->withoutOverlapping(30)
    ->when(fn () => \App\Domain\Informes\ReferrerStatusEmails::enabled());

// Colaboración (segunda revisión de seguridad 2.0, S2): cierra las sesiones vencidas, borra su foto del visor y las
// filas vencidas de la caché en base. En el servidor, su LaunchDaemon (docs/launchd/com.INSTANCIA.colaboracion-depurar.plist).
Schedule::command('colaboracion:depurar')->hourly()->withoutOverlapping(30);

// Demo público: limpieza periódica (la nota de diseño interna). Cada 10 minutos pregunta si ya pasó DEMO_RESTABLECER_HORAS;
// fuera del demo (sin DEMO_PUBLICO o sin DEMO_RESTABLECER_BASE) no corre. En el servidor, su LaunchDaemon
// (docs/launchd/com.INSTANCIA.demo-restablecer.plist).
Schedule::command('demo:restablecer --si-toca')->everyTenMinutes()->withoutOverlapping(60)
    ->when(fn () => \App\Domain\Demo\DemoReset::enabled() && \App\Domain\Demo\DemoReset::intervalHours() > 0);

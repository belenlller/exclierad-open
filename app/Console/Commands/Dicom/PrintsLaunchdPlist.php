<?php

namespace App\Console\Commands\Dicom;

/**
 * Plantilla de LaunchDaemon para los servicios DICOM, con las rutas de esta instalación. launchd los
 * mantiene vivos (KeepAlive) y los arranca con el equipo. Mismo esquema que rad:pacs-ligar
 * (docs/PACS_LIGADO.md): etiqueta `com.<instancia>.<servicio>`, usuario del servidor web.
 */
trait PrintsLaunchdPlist
{
    protected function launchdPlist(string $service, string $artisanCommand, string $user): string
    {
        $php = PHP_BINARY;
        $artisan = base_path('artisan');
        $base = base_path();
        $log = storage_path("logs/{$service}.log");

        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<!-- /Library/LaunchDaemons/com.<instancia>.{$service}.plist ; cargar con: sudo launchctl bootstrap system <ruta> -->
<plist version="1.0">
<dict>
  <key>Label</key><string>com.<instancia>.{$service}</string>
  <key>UserName</key><string>{$user}</string>
  <key>ProgramArguments</key>
  <array>
    <string>{$php}</string>
    <string>{$artisan}</string>
    <string>{$artisanCommand}</string>
  </array>
  <key>WorkingDirectory</key><string>{$base}</string>
  <key>KeepAlive</key><true/>
  <key>RunAtLoad</key><true/>
  <key>ThrottleInterval</key><integer>10</integer>
  <key>StandardOutPath</key><string>{$log}</string>
  <key>StandardErrorPath</key><string>{$log}</string>
</dict>
</plist>

XML;
    }
}

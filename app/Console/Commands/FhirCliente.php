<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\FhirAccessToken;
use App\Models\FhirClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Alta o rotación de un cliente del nodo FHIR (p. ej. «Exclie EMR»). El secreto se muestra UNA sola vez;
 * con --secreto-a=<archivo> se escribe en un archivo 0600 (client_id=… / client_secret=…) y no se imprime.
 * Rotar invalida los tokens vigentes del cliente. En la base solo queda el hash del secreto.
 */
class FhirCliente extends Command
{
    protected $signature = 'fhir:cliente
        {nombre : Nombre del cliente (p. ej. "Exclie EMR")}
        {--ips= : IPs o rangos CIDR permitidos, separados por coma (vacío = cualquiera)}
        {--secreto-a= : Escribe client_id y client_secret en este archivo (0600) en vez de imprimirlos}
        {--deshabilitar : Deshabilita el cliente y revoca sus tokens (no crea ni rota secreto)}
        {--habilitar : Vuelve a habilitar un cliente deshabilitado (rota su secreto)}
        {--restaurar-de= : Vuelve a dar de alta el cliente con el client_id y secreto de este archivo (0600), sin rotar ni imprimir (rearmar la base de un demo sin cambiar las credenciales de quien lo consume)}';

    protected $description = 'Crea o rota (o deshabilita) un cliente servidor a servidor del nodo FHIR';

    public function handle(): int
    {
        $name = trim((string) $this->argument('nombre'));
        if ($name === '' || mb_strlen($name) > 120) {
            $this->error('Nombre inválido (1 a 120 caracteres).');

            return self::FAILURE;
        }

        $client = FhirClient::where('name', $name)->first();

        if ($this->option('deshabilitar')) {
            if (! $client) {
                $this->error("No existe el cliente «{$name}».");

                return self::FAILURE;
            }
            DB::transaction(function () use ($client) {
                $client->forceFill(['disabled_at' => now()])->save();
                FhirAccessToken::where('fhir_client_id', $client->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            }, attempts: 3);
            $this->audit('FHIR_CLIENT_DISABLED', $client);
            $this->info("Cliente «{$name}» deshabilitado; sus tokens quedaron revocados.");

            return self::SUCCESS;
        }

        $ips = $this->parseIps();
        if ($ips === false) {
            return self::FAILURE;
        }

        if ($this->option('restaurar-de') !== null) {
            return $this->restore($name, (string) $this->option('restaurar-de'), $ips);
        }

        $target = $this->option('secreto-a');
        if ($target !== null && ! $this->writableTarget((string) $target)) {
            return self::FAILURE;
        }

        $secret = FhirClient::newSecret();
        $created = $client === null;
        $client = DB::transaction(function () use ($client, $name, $secret, $ips) {
            $client ??= new FhirClient(['name' => $name, 'client_id' => FhirClient::newClientId()]);
            $client->setSecret($secret);
            if ($ips !== null) {
                $client->allowed_ips = $ips ?: null;
            }
            if ($this->option('habilitar') || $client->exists === false) {
                $client->disabled_at = null;
            }
            $client->save();
            FhirAccessToken::where('fhir_client_id', $client->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);

            return $client;
        }, attempts: 3);

        $this->audit($created ? 'FHIR_CLIENT_CREATED' : 'FHIR_CLIENT_ROTATED', $client);

        if ($target !== null) {
            $this->writeSecretFile((string) $target, $client->client_id, $secret);
            $this->info(($created ? 'Cliente creado' : 'Secreto rotado')." para «{$name}». client_id: {$client->client_id}");
            $this->line("Credenciales escritas en {$target} (0600). El secreto no se vuelve a mostrar.");
        } else {
            $this->info(($created ? 'Cliente creado' : 'Secreto rotado')." para «{$name}».");
            $this->line("client_id:     {$client->client_id}");
            $this->line("client_secret: {$secret}");
            $this->warn('Guarda el secreto ahora: no se vuelve a mostrar (en la base solo queda su hash).');
        }
        if ($client->isDisabled()) {
            $this->warn('El cliente sigue DESHABILITADO: usa --habilitar para que pueda pedir tokens.');
        }

        return self::SUCCESS;
    }

    /** Alta con credenciales ya emitidas (archivo de --secreto-a). Solo se guarda el hash; nada se imprime. */
    private function restore(string $name, string $file, ?array $ips): int
    {
        $data = is_file($file) ? parse_ini_string((string) file_get_contents($file), false, INI_SCANNER_RAW) : false;
        $clientId = is_array($data) ? trim((string) ($data['client_id'] ?? '')) : '';
        $secret = is_array($data) ? trim((string) ($data['client_secret'] ?? '')) : '';
        if ($clientId === '' || strlen($secret) < 32 || ! preg_match('/^[A-Za-z0-9_-]{8,64}$/', $clientId)) {
            $this->error('Archivo de credenciales inválido o incompleto.');

            return self::FAILURE;
        }
        $client = FhirClient::where('client_id', $clientId)->first() ?? FhirClient::where('name', $name)->first();
        $client = DB::transaction(function () use ($client, $name, $clientId, $secret, $ips) {
            $client ??= new FhirClient(['name' => $name]);
            $client->client_id = $clientId;
            $client->setSecret($secret);
            if ($ips !== null) {
                $client->allowed_ips = $ips ?: null;
            }
            $client->disabled_at = null;
            $client->save();

            return $client;
        }, attempts: 3);
        $this->audit('FHIR_CLIENT_RESTORED', $client);
        $this->info("Cliente «{$name}» restaurado con sus credenciales. client_id: {$client->client_id}");

        return self::SUCCESS;
    }

    /** @return list<string>|null|false  null = no se pidió cambiar; false = inválido */
    private function parseIps(): array|null|false
    {
        $raw = $this->option('ips');
        if ($raw === null) {
            return null;
        }
        $list = array_values(array_filter(array_map('trim', explode(',', (string) $raw))));
        foreach ($list as $ip) {
            [$addr, $mask] = array_pad(explode('/', $ip, 2), 2, null);
            if (filter_var($addr, FILTER_VALIDATE_IP) === false || ($mask !== null && ! ctype_digit($mask))) {
                $this->error("IP o rango inválido: {$ip}");

                return false;
            }
        }

        return $list;
    }

    private function writableTarget(string $path): bool
    {
        $dir = dirname($path);
        if (! is_dir($dir) || ! is_writable($dir)) {
            $this->error("No puedo escribir en {$dir}.");

            return false;
        }
        if (is_link($path)) {
            $this->error('El destino es un enlace simbólico: no se escribe ahí.');

            return false;
        }

        return true;
    }

    private function writeSecretFile(string $path, string $clientId, string $secret): void
    {
        // Archivo temporal 0600 en el mismo directorio y rename atómico: el secreto nunca queda, ni un instante,
        // en un archivo con permisos más abiertos (aunque el destino ya existiera con otros).
        $old = umask(0077);
        try {
            $tmp = tempnam(dirname($path), '.fhir-');
            chmod($tmp, 0600);
            file_put_contents($tmp, "client_id={$clientId}\nclient_secret={$secret}\n", LOCK_EX);
            rename($tmp, $path);
        } finally {
            umask($old);
        }
    }

    private function audit(string $action, FhirClient $client): void
    {
        AuditLog::create([
            'user_id' => null,
            'action' => $action,
            'model_type' => FhirClient::class,
            'model_id' => $client->id,
            'new_values' => ['nombre' => $client->name, 'client_id' => $client->client_id, 'ips' => $client->allowed_ips],
        ]);
    }
}

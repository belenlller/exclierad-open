<?php

namespace App\Domain\Ai\Services;

use App\Domain\Ai\Exceptions\AiProviderException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Token OAuth2 (scope cloud-platform) para Vertex AI: Claude en Vertex y MedGemma.
 *
 * Orden de búsqueda:
 *  1. Llave de cuenta de servicio en `services.google_cloud.credentials` (GOOGLE_VERTEX_CREDENTIALS).
 *     Es el caso de un servidor propio: ahí NO hay metadata server.
 *  2. Metadata server de Google (Cloud Run / GCE): la SA de runtime, como antes de la mudanza.
 *
 * El token se cachea unos minutos menos de lo que dura y NUNCA se cachea vacío.
 */
final class GoogleCloudToken
{
    public const SCOPE = 'https://www.googleapis.com/auth/cloud-platform';

    public const CACHE_KEY = 'google_cloud.vertex_token';

    private const METADATA_URL = 'http://metadata.google.internal/computeMetadata/v1/instance/service-accounts/default/token';

    private const DEFAULT_TOKEN_URI = 'https://oauth2.googleapis.com/token';

    /** @throws AiProviderException */
    public static function get(): string
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        [$token, $expiresIn] = self::fetch();
        // 5 min de margen; mínimo 60 s para no martillar el endpoint de tokens.
        Cache::put(self::CACHE_KEY, $token, max(60, $expiresIn - 300));

        return $token;
    }

    /**
     * @return array{0:string,1:int} token y segundos de vida
     *
     * @throws AiProviderException
     */
    private static function fetch(): array
    {
        $path = trim((string) config('services.google_cloud.credentials'));
        if ($path !== '') {
            return self::fromServiceAccountKey($path);
        }

        try {
            $r = Http::withHeaders(['Metadata-Flavor' => 'Google'])->timeout(5)->get(self::METADATA_URL);
            $t = $r->json('access_token');
            if ($r->successful() && is_string($t) && $t !== '') {
                return [$t, (int) ($r->json('expires_in') ?? 3600)];
            }
        } catch (\Throwable) {
            // Fuera de Google Cloud no existe el metadata server: cae al mensaje de abajo.
        }

        throw new AiProviderException(
            'No hay credencial de Google para Vertex: define GOOGLE_VERTEX_CREDENTIALS con la ruta de la llave '
            .'de la cuenta de servicio (fuera de Cloud Run no existe el metadata server).',
            500,
        );
    }

    /**
     * Intercambio JWT-bearer (RFC 7523) firmado con la llave privada de la cuenta de servicio.
     *
     * @return array{0:string,1:int}
     *
     * @throws AiProviderException
     */
    private static function fromServiceAccountKey(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new AiProviderException("La llave de la cuenta de servicio de Google no existe o no es legible: {$path}", 500);
        }

        $key = json_decode((string) file_get_contents($path), true);
        if (! is_array($key) || empty($key['client_email']) || empty($key['private_key'])) {
            throw new AiProviderException('La llave de la cuenta de servicio de Google no tiene client_email/private_key.', 500);
        }

        $tokenUri = (string) ($key['token_uri'] ?? self::DEFAULT_TOKEN_URI);
        $now = time();
        $header = ['alg' => 'RS256', 'typ' => 'JWT'];
        if (! empty($key['private_key_id'])) {
            $header['kid'] = $key['private_key_id'];
        }
        $claims = [
            'iss' => $key['client_email'],
            'scope' => self::SCOPE,
            'aud' => $tokenUri,
            'iat' => $now,
            'exp' => $now + 3600,
        ];
        $signingInput = self::b64url(json_encode($header)).'.'.self::b64url(json_encode($claims));

        $privateKey = openssl_pkey_get_private((string) $key['private_key']);
        if ($privateKey === false || ! openssl_sign($signingInput, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new AiProviderException('No se pudo firmar con la llave de la cuenta de servicio de Google.', 500);
        }

        try {
            $r = Http::asForm()->timeout(10)->post($tokenUri, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $signingInput.'.'.self::b64url($signature),
            ]);
        } catch (\Throwable $e) {
            throw new AiProviderException('No se pudo contactar a Google para el token de Vertex: '.$e->getMessage(), 502, $e);
        }

        $t = $r->json('access_token');
        if (! $r->successful() || ! is_string($t) || $t === '') {
            // Sin cuerpo completo: puede traer detalles de la cuenta. Basta el código y el tipo de error.
            throw new AiProviderException(
                "Google rechazó la llave de la cuenta de servicio ({$r->status()} ".($r->json('error') ?? 'sin detalle').').',
                502,
            );
        }

        return [$t, (int) ($r->json('expires_in') ?? 3600)];
    }

    private static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}

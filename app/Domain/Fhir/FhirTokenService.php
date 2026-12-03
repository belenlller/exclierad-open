<?php

namespace App\Domain\Fhir;

use App\Models\FhirAccessToken;
use App\Models\FhirClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * POST /fhir/r4/oauth/token — OAuth 2.0 client_credentials (RFC 6749 §4.4). Credenciales por HTTP Basic o
 * en el cuerpo. Errores con el formato de OAuth (`{"error": …}`), que es lo que esperan los clientes de
 * tokens; el resto del nodo responde OperationOutcome.
 */
final class FhirTokenService
{
    private const PER_IP_PER_MINUTE = 30;

    public function issue(Request $request): JsonResponse
    {
        $ipKey = 'fhir-token-ip:'.strtolower($request->getHost()).':'.$request->ip();
        if (RateLimiter::tooManyAttempts($ipKey, self::PER_IP_PER_MINUTE)) {
            return $this->error(429, 'slow_down', 'Demasiadas solicitudes de token.', ['Retry-After' => (string) RateLimiter::availableIn($ipKey)]);
        }
        RateLimiter::hit($ipKey, 60);

        if ((string) $request->input('grant_type', '') !== 'client_credentials') {
            FhirAudit::record($request, 'token', 400, detail: ['error' => 'unsupported_grant_type']);

            return $this->error(400, 'unsupported_grant_type', 'Solo se admite grant_type=client_credentials.');
        }

        [$clientId, $secret] = $this->credentials($request);
        $client = $clientId !== '' && strlen($clientId) <= 64 ? FhirClient::where('client_id', $clientId)->first() : null;

        if (! $client || ! $client->secretMatches($secret) || $client->isDisabled() || ! $client->allowsIp($request->ip())) {
            FhirAudit::record($request, 'token', 401, detail: ['error' => 'invalid_client'], client: $client);

            return $this->error(401, 'invalid_client', 'Cliente no autorizado.', ['WWW-Authenticate' => 'Basic realm="fhir"']);
        }

        [$token, $plain] = FhirAccessToken::issueFor($client);
        $client->forceFill(['last_used_at' => now()])->save();
        FhirAudit::record($request, 'token', 200, client: $client);

        return new JsonResponse([
            'access_token' => $plain,
            'token_type' => 'Bearer',
            'expires_in' => (int) config('fhir.token_ttl_seconds', 900),
            'scope' => $token->scope,
        ], 200, FhirResponse::PRIVATE_HEADERS, JSON_UNESCAPED_SLASHES);
    }

    /** @return array{0: string, 1: string} */
    private function credentials(Request $request): array
    {
        $header = (string) $request->header('Authorization', '');
        if (preg_match('/^Basic\s+([A-Za-z0-9+\/=]+)$/i', $header, $m)) {
            $decoded = base64_decode($m[1], true);
            if (is_string($decoded) && str_contains($decoded, ':')) {
                [$id, $secret] = explode(':', $decoded, 2);

                return [urldecode($id), urldecode($secret)];
            }
        }

        return [(string) $request->input('client_id', ''), (string) $request->input('client_secret', '')];
    }

    private function error(int $status, string $code, string $description, array $headers = []): JsonResponse
    {
        return new JsonResponse(['error' => $code, 'error_description' => $description], $status, $headers + FhirResponse::PRIVATE_HEADERS);
    }
}

<?php

namespace App\Http\Middleware;

use App\Domain\Fhir\FhirAudit;
use App\Domain\Fhir\FhirContext;
use App\Domain\Fhir\FhirException;
use App\Models\FhirAccessToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer del nodo FHIR: token vigente, cliente activo, IP permitida (si el cliente tiene lista) y límite de
 * peticiones por minuto por cliente (FHIR_RATE_LIMIT, 60). Deja el FhirContext en la petición.
 */
class AuthenticateFhirClient
{
    public function handle(Request $request, Closure $next): Response
    {
        $plain = preg_match('/^Bearer\s+([A-Za-z0-9]{1,256})$/', (string) $request->header('Authorization', ''), $m) ? $m[1] : '';
        $token = $plain !== '' ? FhirAccessToken::findValid($plain) : null;
        $client = $token?->client;

        if (! $client || $client->isDisabled() || ! $client->allowsIp($request->ip())) {
            FhirAudit::record($request, 'auth', 401, detail: ['motivo' => $client ? 'cliente_o_ip' : 'token'], client: $client);
            throw FhirException::unauthorized();
        }

        // Por host y cliente: varios centros pueden compartir el almacén de caché (y repetir ids de cliente).
        $key = 'fhir-client:'.strtolower($request->getHost()).':'.$client->id;
        $limit = (int) config('fhir.rate_limit_per_minute', 60);
        if (RateLimiter::tooManyAttempts($key, $limit)) {
            throw FhirException::tooMany(RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key, 60);

        $request->attributes->set(FhirContext::ATTRIBUTE, FhirContext::fromRequest($request, $client, $token));

        return $next($request);
    }
}

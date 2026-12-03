<?php

namespace App\Domain\Fhir;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Respuestas del nodo: application/fhir+json, sin caché y sin indexar (contrato §Reglas). */
final class FhirResponse
{
    public const CONTENT_TYPE = 'application/fhir+json; charset=utf-8';

    /** Cabeceras que llevan TODAS las respuestas de /fhir (también errores y el PDF). */
    public const PRIVATE_HEADERS = [
        'Cache-Control' => 'no-store, no-cache, must-revalidate, private, max-age=0',
        'Pragma' => 'no-cache',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive, nosnippet',
        'Referrer-Policy' => 'no-referrer',
    ];

    public static function json(array $resource, int $status = 200, array $headers = []): JsonResponse
    {
        return new JsonResponse($resource, $status, ['Content-Type' => self::CONTENT_TYPE] + $headers + self::PRIVATE_HEADERS,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function outcome(int $status, string $code, string $diagnostics, array $headers = []): JsonResponse
    {
        return self::json([
            'resourceType' => 'OperationOutcome',
            'issue' => [[
                'severity' => $status >= 500 ? 'fatal' : 'error',
                'code' => $code,
                'diagnostics' => $diagnostics,
            ]],
        ], $status, $headers);
    }

    /**
     * Bundle searchset. `$entries` = lista de [tipo, recurso]; fullUrl = <base>/fhir/r4/<tipo>/<id>.
     *
     * @param  list<array>  $resources
     */
    public static function bundle(Request $request, array $resources): JsonResponse
    {
        $base = FhirContext::baseUrl($request);

        return self::json([
            'resourceType' => 'Bundle',
            'type' => 'searchset',
            'meta' => ['source' => $base, 'lastUpdated' => now()->toIso8601String()],
            'total' => count($resources),
            'link' => [['relation' => 'self', 'url' => $base.'/'.ltrim($request->getRequestUri(), '/')]],
            'entry' => array_map(fn (array $r) => [
                'fullUrl' => $base.'/fhir/r4/'.$r['resourceType'].'/'.$r['id'],
                'resource' => $r,
                'search' => ['mode' => 'match'],
            ], $resources),
        ]);
    }

    /** Aplica las cabeceras privadas a cualquier respuesta (middleware y renderizador de errores). */
    public static function harden(Response $response): Response
    {
        foreach (self::PRIVATE_HEADERS as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }
}

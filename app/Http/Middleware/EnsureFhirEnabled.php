<?php

namespace App\Http\Middleware;

use App\Domain\Fhir\FhirException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Nodo FHIR apagado (FHIR_ENABLED, por omisión false): 404 en /fhir y en /visor/firmado. */
class EnsureFhirEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('fhir.enabled')) {
            throw FhirException::notFound();
        }

        return $next($request);
    }
}

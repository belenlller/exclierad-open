<?php

namespace App\Http\Middleware;

use App\Domain\Fhir\FhirResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** noindex + no-store en TODA respuesta del nodo (también errores, PDF y DICOMweb). */
class FhirResponseHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        return FhirResponse::harden($next($request));
    }
}

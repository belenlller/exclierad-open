<?php

namespace App\Http\Controllers\Fhir;

use App\Domain\Fhir\CapabilityStatement;
use App\Domain\Fhir\FhirDicomWeb;
use App\Domain\Fhir\FhirException;
use App\Domain\Fhir\FhirNode;
use App\Domain\Fhir\FhirResponse;
use App\Domain\Fhir\FhirTokenService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Nodo FHIR R4 de solo lectura (docs/NODO_FHIR.md). La lógica vive en App\Domain\Fhir. */
class FhirController extends Controller
{
    public function metadata(Request $request): JsonResponse
    {
        return FhirResponse::json(CapabilityStatement::for($request));
    }

    public function token(Request $request, FhirTokenService $tokens): JsonResponse
    {
        return $tokens->issue($request);
    }

    public function patient(Request $request, FhirNode $node): JsonResponse
    {
        return $node->searchPatient($request);
    }

    public function forPatient(Request $request, FhirNode $node, string $resource): JsonResponse
    {
        return $node->searchForPatient($request, $resource);
    }

    public function dicomweb(Request $request, FhirDicomWeb $dicomweb, string $path = ''): Response
    {
        return $dicomweb->handle($request, $path);
    }

    public function notFound(): never
    {
        throw FhirException::notFound();
    }
}

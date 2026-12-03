<?php

namespace App\Domain\Fhir;

use Illuminate\Http\Request;

/** GET /fhir/r4/metadata (sin token): lo que este nodo soporta. */
final class CapabilityStatement
{
    public static function for(Request $request): array
    {
        $base = FhirContext::baseUrl($request);
        $patientParam = [['name' => 'patient', 'type' => 'reference', 'documentation' => 'Id opaco devuelto por Patient?identifier=.']];
        $resources = [[
            'type' => 'Patient',
            'interaction' => [['code' => 'search-type']],
            'searchParam' => [['name' => 'identifier', 'type' => 'token', 'documentation' => FhirMapper::CURP_SYSTEM.'|<CURP>. Nunca por nombre.']],
        ]];
        foreach (FhirNode::PATIENT_RESOURCES as $type) {
            $params = $patientParam;
            if ($type === 'Observation') {
                $params[] = ['name' => 'category', 'type' => 'token'];
            }
            $resources[] = ['type' => $type, 'interaction' => [['code' => 'search-type']], 'searchParam' => $params];
        }

        return [
            'resourceType' => 'CapabilityStatement',
            'status' => 'active',
            'date' => now()->toDateString(),
            'kind' => 'instance',
            'fhirVersion' => '4.0.1',
            'format' => ['json'],
            'meta' => ['source' => $base],
            'software' => ['name' => (string) config('brand.product', 'ExclieRAD')],
            'implementation' => ['description' => 'Nodo de imagen de la red de salud Exclie (contrato de nodo v1, solo lectura).', 'url' => $base.'/fhir/r4'],
            'rest' => [[
                'mode' => 'server',
                'documentation' => 'Lecturas de paciente con X-Exclie-Consent (o X-Exclie-Break-Glass: motivo). Imágenes por '.$base.'/fhir/r4/dicomweb con StudyInstanceUID explícito.'
                    .(config('fhir.consent_mode') === 'demo' ? ' MODO DEMO: consentimiento simulado (ids con prefijo demo-).' : ''),
                'security' => [
                    'service' => [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/restful-security-service', 'code' => 'OAuth']]]],
                    'extension' => [[
                        'url' => 'http://fhir-registry.smarthealthit.org/StructureDefinition/oauth-uris',
                        'extension' => [['url' => 'token', 'valueUri' => $base.'/fhir/r4/oauth/token']],
                    ]],
                    'description' => 'OAuth 2.0 client_credentials; token Bearer de 15 min; alcance system/*.read.',
                ],
                'resource' => $resources,
            ]],
        ];
    }
}

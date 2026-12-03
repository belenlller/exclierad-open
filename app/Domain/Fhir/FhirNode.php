<?php

namespace App\Domain\Fhir;

use App\Enums\StudyStatus;
use App\Models\FhirPatientRef;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\PatientAntecedent;
use App\Models\Study;
use App\Services\InterpretationPdfService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * Búsquedas del nodo FHIR (contrato §Recursos). Todas pasan por el paciente: primero se le encuentra por
 * CURP verificada (`Patient?identifier=`) y luego se pregunta por sus recursos con el id opaco
 * (`?patient=`). Sin consentimiento (o puerta de emergencia) válido no hay datos: 404 uniforme.
 */
final class FhirNode
{
    /** Recursos que abre la puerta de emergencia (lo esencial). Los demás: 403 sin datos. */
    public const BREAK_GLASS_RESOURCES = ['Patient', 'AllergyIntolerance', 'MedicationStatement', 'Condition', 'Observation', 'DiagnosticReport'];

    public const PATIENT_RESOURCES = ['DiagnosticReport', 'ImagingStudy', 'ServiceRequest', 'Observation', 'AllergyIntolerance', 'Condition', 'MedicationStatement'];

    private const CURP_PATTERN = '/^[A-Z]{4}\d{6}[HMX][A-Z]{5}[A-Z0-9]\d$/';

    private const MAX_ENTRIES = 200;

    public function __construct(
        private readonly ConsentGate $gate,
        private readonly InterpretationPdfService $pdfs,
    ) {}

    /** GET /fhir/r4/Patient?identifier=http://www.renapo.gob.mx/curp|<CURP> — 0 o 1; nunca por nombre. */
    public function searchPatient(Request $request): JsonResponse
    {
        return $this->audited($request, 'Patient', function (FhirContext $ctx, \stdClass $trace) use ($request) {
            foreach (['name', 'family', 'given', 'birthdate', 'phone', 'email', 'address', 'telecom', '_content', '_text'] as $param) {
                if ($request->query->has($param)) {
                    throw FhirException::notSupported('Este nodo solo busca pacientes por CURP (identifier).');
                }
            }

            [$system, $value] = array_pad(explode('|', (string) $request->query('identifier', ''), 2), 2, '');
            if (! in_array($system, [FhirMapper::CURP_SYSTEM, FhirMapper::CURP_OID], true)) {
                throw FhirException::invalid('Se requiere identifier='.FhirMapper::CURP_SYSTEM.'|<CURP>.');
            }

            $curp = strtoupper(trim($value));
            $matches = preg_match(self::CURP_PATTERN, $curp)
                ? Patient::vigentes()->where('curp', $curp)->whereNotNull('curp_verified_at')->orderBy('id')->get()
                : collect();
            $patient = $matches->first();
            if ($matches->count() > 1) {
                $trace->detail['duplicados'] = $matches->count(); // expedientes repetidos sin unificar: se devuelve el más antiguo
            }

            $patient = $this->authorize($ctx, $trace, $patient, 'Patient');

            return FhirResponse::bundle($request, [$this->mapper($request)->patient($patient)]);
        });
    }

    /** GET /fhir/r4/<Recurso>?patient=<id> */
    public function searchForPatient(Request $request, string $resource): JsonResponse
    {
        return $this->audited($request, $resource, function (FhirContext $ctx, \stdClass $trace) use ($request, $resource) {
            $ref = preg_replace('#^Patient/#', '', trim((string) $request->query('patient', '')));
            if ($ref === '') {
                throw FhirException::invalid('Se requiere patient=<id> (el id que devolvió Patient?identifier=).');
            }

            $id = FhirPatientRef::patientIdFor($ref);
            $patient = $id !== null ? Patient::find(Patient::currentIdFor($id)) : null;
            $patient = $this->authorize($ctx, $trace, $patient, $resource);
            $mapper = $this->mapper($request);

            $resources = match ($resource) {
                'DiagnosticReport' => $this->diagnosticReports($request, $ctx, $patient, $mapper, $trace->access === ConsentGate::BREAK_GLASS),
                'ImagingStudy' => $this->imagingStudies($request, $ctx, $patient, $mapper),
                'ServiceRequest' => $this->studies($patient, withCancelled: true)->map(fn (Study $s) => $mapper->serviceRequest($s))->all(),
                'AllergyIntolerance' => PatientAllergy::where('patient_id', $patient->id)->orderBy('id')->limit(self::MAX_ENTRIES)->get()
                    ->map(fn (PatientAllergy $a) => $mapper->allergy($a, $patient))->all(),
                'Condition' => PatientAntecedent::where('patient_id', $patient->id)->where('type', 'patologico')->orderBy('id')->limit(self::MAX_ENTRIES)->get()
                    ->map(fn (PatientAntecedent $a) => $mapper->condition($a, $patient))->all(),
                // Un centro de imagen no lleva resultados de laboratorio, tipo de sangre ni medicamentos:
                // Bundle vacío y válido (el contrato es el mismo para todos los nodos).
                'Observation', 'MedicationStatement' => [],
                default => throw FhirException::notFound(),
            };
            $trace->detail['total'] = count($resources);

            return FhirResponse::bundle($request, $resources);
        });
    }

    /**
     * Paciente + derecho de acceso, o el 404 uniforme (no existe / CURP sin verificar / sin consentimiento).
     * La puerta de emergencia solo abre lo esencial: el resto es 403 sin datos.
     */
    private function authorize(FhirContext $ctx, \stdClass $trace, ?Patient $patient, string $resource): Patient
    {
        if (! $patient) {
            throw FhirException::notFound();
        }
        $trace->patientId = $patient->id;

        $access = $this->gate->decide($ctx, $patient);
        if ($access === null) {
            throw FhirException::notFound();
        }
        $trace->access = $access;

        if ($access === ConsentGate::BREAK_GLASS && ! in_array($resource, self::BREAK_GLASS_RESOURCES, true)) {
            throw FhirException::forbidden('La puerta de emergencia solo abre alergias, medicamentos, padecimientos activos, tipo de sangre e informes de los últimos 30 días.');
        }

        return $patient;
    }

    /** @return list<array> */
    private function diagnosticReports(Request $request, FhirContext $ctx, Patient $patient, FhirMapper $mapper, bool $breakGlass): array
    {
        $since = now()->subDays((int) config('fhir.break_glass_report_days', 30));
        $out = [];
        foreach ($this->studies($patient) as $study) {
            $reports = $this->pdfs->currentFor($study, approvedOnly: true);
            if ($reports->isEmpty()) {
                continue;
            }
            $issued = $reports->max('approved_at') ?? $study->study_date;
            if ($breakGlass && ($issued === null || $issued->lessThan($since))) {
                continue;
            }
            $pdf = $this->signedUrl($request, 'fhir.report.pdf', ['study' => $study->id, 'c' => $ctx->client->id]);
            $out[] = $mapper->diagnosticReport($study, $reports, $pdf);
        }

        return $out;
    }

    /** @return list<array> */
    private function imagingStudies(Request $request, FhirContext $ctx, Patient $patient, FhirMapper $mapper): array
    {
        $out = [];
        foreach ($this->studies($patient) as $study) {
            $uids = $study->pacsUids();
            if ($uids === []) {
                continue;
            }
            $viewer = $this->signedUrl($request, 'fhir.viewer', ['s' => $study->id, 'c' => $ctx->client->id]);
            $out[] = $mapper->imagingStudy($study, $uids, $viewer);
        }

        return $out;
    }

    /** @return \Illuminate\Support\Collection<int, Study> */
    private function studies(Patient $patient, bool $withCancelled = false)
    {
        return Study::with(['studyTypes.modality', 'doctor', 'patient'])
            ->where('patient_id', $patient->id)
            ->when(! $withCancelled, fn ($q) => $q->where('status', '!=', StudyStatus::CANCELADO->value))
            ->orderByDesc('study_date')->orderByDesc('id')
            ->limit(self::MAX_ENTRIES)
            ->get();
    }

    /** Enlace firmado RELATIVO (no depende del esquema que vea Laravel detrás del frontal) + https://<host>. */
    private function signedUrl(Request $request, string $route, array $params): string
    {
        $ttl = (int) config('fhir.signed_url_ttl_seconds', 900);

        $params['h'] = FhirContext::hostTag($request); // atado a ESTE centro (ver hostTag)

        return FhirContext::baseUrl($request).URL::temporarySignedRoute($route, now()->addSeconds($ttl), $params, absolute: false);
    }

    private function mapper(Request $request): FhirMapper
    {
        return new FhirMapper(FhirContext::baseUrl($request));
    }

    /** Ejecuta la búsqueda y la deja en la bitácora del nodo, salga bien o con error. */
    private function audited(Request $request, string $resource, callable $search): JsonResponse
    {
        $ctx = FhirContext::of($request);
        $trace = (object) ['patientId' => null, 'access' => null, 'detail' => []];

        try {
            $response = $search($ctx, $trace);
        } catch (FhirException $e) {
            FhirAudit::record($request, 'search', $e->status, $ctx, $resource, $trace->patientId, $trace->access, $trace->detail);
            throw $e;
        }

        FhirAudit::record($request, 'search', $response->getStatusCode(), $ctx, $resource, $trace->patientId, $trace->access, $trace->detail);

        return $response;
    }
}

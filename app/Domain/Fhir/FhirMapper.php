<?php

namespace App\Domain\Fhir;

use App\Enums\StudyStatus;
use App\Models\FhirPatientRef;
use App\Models\Interpretation;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\PatientAntecedent;
use App\Models\Study;
use Illuminate\Support\Collection;

/**
 * Del modelo de ExclieRAD a recursos FHIR R4 mínimos. Ids opacos (HMAC del id interno; el de Patient
 * vive en fhir_patient_refs). Nada de la praxis interna sale: del informe solo la conclusión aprobada y
 * el PDF firmado por enlace de 15 min.
 */
final class FhirMapper
{
    public const CURP_SYSTEM = 'http://www.renapo.gob.mx/curp';

    public const CURP_OID = 'urn:oid:2.16.840.1.113883.4.629';

    /** Modalidad del catálogo de la app → modalidad DICOM (DCM). */
    private const APP_TO_DICOM = [
        'TC' => 'CT', 'CT' => 'CT', 'RM' => 'MR', 'MR' => 'MR', 'RX' => 'CR', 'CR' => 'CR', 'DX' => 'DX',
        'US' => 'US', 'MG' => 'MG', 'DO' => 'BMD', 'DEN' => 'BMD', 'BMD' => 'BMD', 'MN' => 'NM', 'NM' => 'NM',
        'PET' => 'PT', 'PT' => 'PT', 'FL' => 'RF', 'RF' => 'RF', 'XA' => 'XA', 'PX' => 'PX', 'IO' => 'IO',
    ];

    public function __construct(private readonly string $base) {}

    public static function opaqueId(string $type, int $id): string
    {
        return strtolower(substr($type, 0, 2)).substr(hash_hmac('sha256', "fhir-{$type}|{$id}", (string) config('app.key')), 0, 30);
    }

    public function meta(): array
    {
        return ['source' => $this->base];
    }

    public function patientReference(Patient $patient): array
    {
        return ['reference' => 'Patient/'.FhirPatientRef::forPatient($patient)];
    }

    public function patient(Patient $patient): array
    {
        $given = trim((string) $patient->first_name);
        $family = trim(implode(' ', array_filter([$patient->paternal_last_name, $patient->maternal_last_name], fn ($v) => trim((string) $v) !== '')));

        return array_filter([
            'resourceType' => 'Patient',
            'id' => FhirPatientRef::forPatient($patient),
            'meta' => $this->meta(),
            'identifier' => [[
                'use' => 'official',
                'system' => self::CURP_SYSTEM,
                'value' => (string) $patient->curp,
                'type' => ['text' => 'CURP'],
            ]],
            'name' => [array_filter([
                'use' => 'official',
                'text' => trim("{$given} {$family}"),
                'family' => $family ?: null,
                'given' => $given !== '' ? [$given] : null,
            ])],
            'gender' => match (strtoupper((string) $patient->gender)) {
                'F' => 'female',
                'M' => 'male',
                default => 'unknown',
            },
            'birthDate' => $patient->birth_date?->format('Y-m-d'),
        ], fn ($v) => $v !== null);
    }

    public function dicomModality(?string $appCode): string
    {
        $code = strtoupper(trim((string) $appCode));

        return self::APP_TO_DICOM[$code] ?? 'OT';
    }

    /** Nombres de los servicios del estudio y su modalidad principal (DICOM). */
    private function describe(Study $study): array
    {
        $types = $study->studyTypes;
        $names = $types->pluck('name')->filter()->implode(' + ');
        $modality = $this->dicomModality($types->first()?->modality?->code);

        return [$names !== '' ? $names : 'Estudio de imagen', $modality];
    }

    private function practitioner(?string $name, ?string $cedula = null): ?array
    {
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }

        return array_filter([
            'display' => $name,
            'identifier' => $cedula ? ['system' => 'https://cedulaprofesional.sep.gob.mx', 'value' => (string) $cedula] : null,
        ]);
    }

    /**
     * Un DiagnosticReport por estudio con informe(s) aprobado(s) vigente(s): mismo documento que el PDF
     * del centro (un PDF por estudio, uno o varios servicios).
     *
     * @param  Collection<int, Interpretation>  $reports
     */
    public function diagnosticReport(Study $study, Collection $reports, string $pdfUrl): array
    {
        [$names, $modality] = $this->describe($study);
        $issued = $reports->max('approved_at') ?? $study->study_date;
        $approver = $reports->first()?->approved_by ? \App\Models\User::find($reports->first()->approved_by)?->name : null;
        $conclusion = $reports->pluck('impresion')->filter(fn ($v) => trim((string) $v) !== '')->implode("\n");
        $amended = $reports->contains(fn (Interpretation $i) => (int) $i->version > 1);

        return array_filter([
            'resourceType' => 'DiagnosticReport',
            'id' => self::opaqueId('DiagnosticReport', $study->id),
            'meta' => $this->meta(),
            'status' => $amended ? 'amended' : 'final',
            'category' => [[
                'coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/v2-0074', 'code' => 'RAD', 'display' => 'Radiology']],
            ]],
            'code' => ['text' => $names, 'coding' => [['system' => 'http://dicom.nema.org/resources/ontology/DCM', 'code' => $modality]]],
            'subject' => $this->patientReference($study->patient),
            'effectiveDateTime' => $study->study_date?->toIso8601String(),
            'issued' => $issued?->toIso8601String(),
            'resultsInterpreter' => ($p = $this->practitioner($approver)) ? [$p] : null,
            'imagingStudy' => $study->pacs_study_uid ? [['reference' => 'ImagingStudy/'.self::opaqueId('ImagingStudy', $study->id)]] : null,
            'conclusion' => $conclusion !== '' ? $conclusion : null,
            'presentedForm' => [[
                'contentType' => 'application/pdf',
                'language' => 'es-MX',
                'url' => $pdfUrl,
                'title' => 'Interpretación: '.$names,
                'creation' => $issued?->toIso8601String(),
            ]],
        ], fn ($v) => $v !== null);
    }

    /**
     * Un ImagingStudy por estudio con imágenes en el PACS (todos sus StudyInstanceUID como identifiers).
     * `endpoint` apunta al proxy DICOMweb del nodo (mismo Bearer, UID explícito).
     *
     * @param  list<string>  $uids
     */
    public function imagingStudy(Study $study, array $uids, ?string $viewerUrl): array
    {
        [$names, $modality] = $this->describe($study);

        return array_filter([
            'resourceType' => 'ImagingStudy',
            'id' => self::opaqueId('ImagingStudy', $study->id),
            'meta' => $this->meta(),
            'contained' => [[
                'resourceType' => 'Endpoint',
                'id' => 'dicomweb',
                'status' => 'active',
                'connectionType' => ['system' => 'http://terminology.hl7.org/CodeSystem/endpoint-connection-type', 'code' => 'dicom-wado-rs'],
                'payloadType' => [['text' => 'DICOM']],
                'payloadMimeType' => ['application/dicom', 'application/dicom+json'],
                'address' => $this->base.'/fhir/r4/dicomweb',
            ]],
            'extension' => $viewerUrl ? [[
                'url' => 'https://exclie.com/fhir/StructureDefinition/visor-firmado',
                'valueUrl' => $viewerUrl,
            ]] : null,
            'identifier' => array_map(fn (string $uid) => [
                'system' => 'urn:dicom:uid',
                'value' => 'urn:oid:'.$uid,
            ], $uids),
            'status' => 'available',
            'modality' => [['system' => 'http://dicom.nema.org/resources/ontology/DCM', 'code' => $modality]],
            'subject' => $this->patientReference($study->patient),
            'started' => $study->study_date?->toIso8601String(),
            'basedOn' => [['reference' => 'ServiceRequest/'.self::opaqueId('ServiceRequest', $study->id)]],
            'endpoint' => [['reference' => '#dicomweb']],
            'description' => $names,
        ], fn ($v) => $v !== null);
    }

    /** La orden que recibió el centro (quién la pidió). */
    public function serviceRequest(Study $study): array
    {
        [$names, $modality] = $this->describe($study);
        $doctor = $study->doctor;

        return array_filter([
            'resourceType' => 'ServiceRequest',
            'id' => self::opaqueId('ServiceRequest', $study->id),
            'meta' => $this->meta(),
            'status' => match ($study->status) {
                StudyStatus::CANCELADO => 'revoked',
                StudyStatus::APROBADO, StudyStatus::ENTREGADO, StudyStatus::RETRASO, StudyStatus::PARA_ENTREGA => 'completed',
                default => 'active',
            },
            'intent' => 'order',
            'category' => [['coding' => [['system' => 'http://snomed.info/sct', 'code' => '363679005', 'display' => 'Imaging']]]],
            'code' => ['text' => $names, 'coding' => [['system' => 'http://dicom.nema.org/resources/ontology/DCM', 'code' => $modality]]],
            'subject' => $this->patientReference($study->patient),
            'occurrenceDateTime' => $study->study_date?->toIso8601String(),
            'authoredOn' => $study->created_at?->toIso8601String(),
            'requester' => $this->practitioner($doctor?->name, $doctor?->professional_id),
        ], fn ($v) => $v !== null);
    }

    public function allergy(PatientAllergy $allergy, Patient $patient): array
    {
        return array_filter([
            'resourceType' => 'AllergyIntolerance',
            'id' => self::opaqueId('AllergyIntolerance', $allergy->id),
            'meta' => $this->meta(),
            'clinicalStatus' => ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/allergyintolerance-clinical', 'code' => 'active']]],
            'code' => ['text' => (string) $allergy->substance],
            'criticality' => match (mb_strtolower((string) $allergy->severity)) {
                'grave', 'severa', 'alta' => 'high',
                'leve', 'baja' => 'low',
                default => null,
            },
            'patient' => $this->patientReference($patient),
            'reaction' => $allergy->reaction ? [['manifestation' => [['text' => (string) $allergy->reaction]]]] : null,
            'recordedDate' => $allergy->created_at?->toIso8601String(),
        ], fn ($v) => $v !== null);
    }

    /** Antecedentes personales patológicos → Condition activa (lista de problemas). */
    public function condition(PatientAntecedent $antecedent, Patient $patient): array
    {
        return [
            'resourceType' => 'Condition',
            'id' => self::opaqueId('Condition', $antecedent->id),
            'meta' => $this->meta(),
            'clinicalStatus' => ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/condition-clinical', 'code' => 'active']]],
            'category' => [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/condition-category', 'code' => 'problem-list-item']]]],
            'code' => ['text' => (string) $antecedent->description],
            'subject' => $this->patientReference($patient),
            'recordedDate' => $antecedent->created_at?->toIso8601String(),
        ];
    }
}

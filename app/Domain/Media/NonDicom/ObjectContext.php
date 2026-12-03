<?php

namespace App\Domain\Media\NonDicom;

use App\Domain\Media\DicomUid;
use App\Models\DicomEncapsulation;
use App\Models\Patient;
use App\Models\Study;

/**
 * A quién y a qué estudio pertenece un objeto no DICOM, en etiquetas DICOM. Es lo que liga el objeto al
 * paciente y al estudio dentro del PACS y lo que el registro (dicom_encapsulations) guarda como metadatos
 * del documento (correspondencia con XDS en docs/NO_DICOM_XDS.md).
 */
final class ObjectContext
{
    public function __construct(
        public readonly string $patientId,
        public readonly string $patientName,
        public readonly ?string $birthDate,
        public readonly ?string $sex,
        public readonly string $studyUid,
        public readonly ?string $accession,
        public readonly ?string $studyDate,
        public readonly ?string $studyDescription,
        public readonly ?string $referringPhysician,
        public readonly ?int $patientDbId = null,
        public readonly ?int $studyDbId = null,
    ) {}

    /**
     * Contexto de un estudio de la app. El StudyInstanceUID es el del PACS si el estudio ya está ligado (el
     * objeto cae en el mismo estudio que las imágenes); si no, el último que se generó para ese estudio, o
     * uno nuevo. AccessionNumber = folio del estudio; PatientID = número de expediente (así lo empareja
     * rad:pacs-ligar).
     */
    public static function forStudy(Study $study): self
    {
        $study->loadMissing(['patient', 'studyTypes:id,name', 'doctor']);
        $uid = $study->pacsUids()[0]
            ?? DicomEncapsulation::where('study_id', $study->id)->latest('id')->value('study_instance_uid')
            ?? DicomUid::generate();

        return new self(
            patientId: (string) Patient::currentIdFor((int) $study->patient_id),
            patientName: self::personName($study->patient),
            birthDate: self::birthDate($study->patient),
            sex: self::sex($study->patient?->gender),
            studyUid: $uid,
            accession: (string) $study->id,
            studyDate: $study->study_date?->format('Ymd'),
            studyDescription: mb_substr((string) $study->studyTypes->pluck('name')->implode(', '), 0, 64) ?: null,
            referringPhysician: $study->doctor ? mb_substr(trim((string) ($study->doctor->name ?? '')), 0, 64) ?: null : null,
            patientDbId: (int) $study->patient_id,
            studyDbId: (int) $study->id,
        );
    }

    /** Contexto de un paciente sin estudio (adjunto del expediente general): un estudio DICOM propio. */
    public static function forPatient(Patient $patient, ?string $studyUid = null): self
    {
        return new self(
            patientId: (string) Patient::currentIdFor((int) $patient->id),
            patientName: self::personName($patient),
            birthDate: self::birthDate($patient),
            sex: self::sex($patient->gender),
            studyUid: $studyUid ?? DicomUid::generate(),
            accession: null,
            studyDate: now()->format('Ymd'),
            studyDescription: 'Documentos del expediente',
            referringPhysician: null,
            patientDbId: (int) $patient->id,
        );
    }

    /** «Paterno Materno^Nombre» (PN de DICOM), sin caracteres de control ni separadores sueltos. */
    public static function personName(?Patient $p): string
    {
        if (! $p) {
            return '';
        }
        $clean = fn ($s) => trim(preg_replace('/[\^\\\\=\x00-\x1f]+/u', ' ', (string) $s));
        $last = trim($clean($p->paternal_last_name).' '.$clean($p->maternal_last_name));

        return mb_substr($last.'^'.$clean($p->first_name), 0, 64);
    }

    private static function birthDate(?Patient $p): ?string
    {
        $d = $p?->birth_date?->format('Ymd');

        return $d && $d !== '19000101' ? $d : null; // 1900-01-01 = sin dato
    }

    /** En la app: M, F u O (y «Otro» en registros viejos). */
    private static function sex(?string $gender): ?string
    {
        return match (mb_strtoupper(trim((string) $gender))) {
            'M', 'MASCULINO', 'HOMBRE' => 'M',
            'F', 'FEMENINO', 'MUJER' => 'F',
            '' => null,
            default => 'O',
        };
    }

    /** Pares -k de DCMTK con el paciente y el estudio. */
    public function dcmtkKeys(): array
    {
        $keys = [
            '0010,0010' => $this->patientName,
            '0010,0020' => $this->patientId,
            '0010,0030' => (string) $this->birthDate,
            '0010,0040' => (string) $this->sex,
            '0020,000D' => $this->studyUid,
            '0008,0050' => (string) $this->accession,
            '0008,0020' => (string) $this->studyDate,
            '0008,1030' => (string) $this->studyDescription,
            '0008,0090' => (string) $this->referringPhysician,
        ];
        $args = [];
        foreach ($keys as $tag => $value) {
            $args[] = '-k';
            $args[] = $tag.'='.$value;
        }

        return $args;
    }
}

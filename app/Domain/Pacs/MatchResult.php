<?php

namespace App\Domain\Pacs;

use App\Models\PacsStudy;

/** Decisión del emparejamiento para un estudio del PACS. */
final class MatchResult
{
    public const BY_PATIENT_ID = 'patient_id';

    public const BY_NAME_DOB = 'name_dob';

    public const BY_NAME_DATE = 'name_date';

    public const BY_MANUAL = 'manual';

    /**
     * @param  list<int>  $studyIds  estudios a ligar (solo con estado linked)
     * @param  list<int>  $candidateStudyIds  propuestas para la bandeja (review / unmatched)
     */
    private function __construct(
        public readonly string $state,
        public readonly ?string $matchedBy,
        public readonly string $note,
        public readonly ?int $patientId,
        public readonly array $studyIds,
        public readonly array $candidateStudyIds,
        // Sede del estudio DICOM (PacsSite): unidad asignada y código leído del AccessionNumber.
        public readonly ?int $branchId = null,
        public readonly ?string $siteCode = null,
        public readonly ?int $equipmentId = null,
    ) {}

    /**
     * Aplica la sede: guarda unidad y código y, si la sede no permite ligar solo (código sin unidad o sin
     * código fuera de fecha), lo que iba a ligarse pasa a revisión con esos estudios como propuesta.
     */
    public function withSite(PacsSite $site): self
    {
        $note = ! $site->autoLink && $site->reason ? mb_substr($site->reason.'. '.$this->note, 0, 191) : $this->note;
        if ($this->state === PacsStudy::LINKED && ! $site->autoLink) {
            return new self(PacsStudy::REVIEW, $this->matchedBy, $note, $this->patientId, [], $this->studyIds, $site->branchId, $site->code, $site->equipmentId);
        }

        return new self($this->state, $this->matchedBy, $note, $this->patientId, $this->studyIds, $this->candidateStudyIds, $site->branchId, $site->code, $site->equipmentId);
    }

    public static function linked(string $matchedBy, string $note, int $patientId, array $studyIds): self
    {
        return new self(PacsStudy::LINKED, $matchedBy, $note, $patientId, self::ids($studyIds), []);
    }

    public static function review(?string $matchedBy, string $note, ?int $patientId, iterable $candidateStudyIds): self
    {
        return new self(PacsStudy::REVIEW, $matchedBy, $note, $patientId, [], self::ids($candidateStudyIds));
    }

    public static function unmatched(string $note, ?int $patientId = null): self
    {
        return new self(PacsStudy::UNMATCHED, null, $note, $patientId, [], []);
    }

    /** @return list<int> */
    private static function ids(iterable $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $out[(int) $id] = true;
        }
        $out = array_keys($out);
        sort($out);

        return $out;
    }
}

<?php

namespace App\Domain\Pacs;

use App\Enums\StudyStatus;
use App\Models\Patient;
use App\Models\Study;
use Illuminate\Support\Collection;

/**
 * Empareja un estudio del PACS con los estudios de la app, en este orden (ver
 * docs/PACS_LIGADO.md):
 *
 *  1. **PatientID = número de expediente** + fecha del estudio,
 *     con el nombre o la fecha de nacimiento como confirmación. Sin confirmación (un ID mal tecleado que cae
 *     en el expediente de otra persona) no se liga: se busca por nombre y, si nada cuadra, va a revisión.
 *  2. **Nombre normalizado + fecha de nacimiento** + fecha del estudio. Atrapa los IDs con error de dedo o
 *     vacíos. Con un solo expediente posible se liga solo; con varios, a revisión.
 *  3. **Nombre + fecha del estudio**, con candado contra homónimos: se descarta el candidato con fecha de
 *     nacimiento contradictoria. Nunca se liga solo: va a revisión. Si el DICOM trae el número de otro
 *     expediente que existe, la bandeja muestra las dos opciones.
 *
 * Dentro del día del paciente se escoge el estudio por modalidad y, si hay varios, por la región que
 * mencionan las descripciones DICOM. Una sesión que cubre varios servicios se liga a todos.
 *
 * Antes de todo se lee la sede del AccessionNumber (PacsSite): con sede, solo se buscan estudios de esa
 * unidad; sin sede segura, se buscan en todas pero nunca se liga solo (va a revisión).
 */
class StudyMatcher
{
    /** Días alrededor de la fecha DICOM que se proponen en la bandeja si ese día no hay estudio. */
    private const NEAR_DAYS = 3;

    /** Unidad a la que se limita la búsqueda de estudios (la de la sede del DICOM), o null. */
    private ?int $branchId = null;

    public function match(DicomStudyData $d): MatchResult
    {
        $site = PacsSite::classify($d);
        $this->branchId = $site->autoLink ? $site->branchId : null;

        try {
            return $this->matchWithin($d)->withSite($site);
        } finally {
            $this->branchId = null;
        }
    }

    private function matchWithin(DicomStudyData $d): MatchResult
    {
        if ($d->studyDate === null) {
            return MatchResult::unmatched('El DICOM no trae fecha del estudio');
        }
        $name = NameMatcher::tokens($d->patientName);

        // 1) PatientID = expediente.
        $byId = $this->patientFromDicomId($d->patientId);
        if ($byId && $this->identityConfirmed($d, $name, $byId)) {
            $day = $this->studiesOn($byId->id, $d->studyDate);
            if ($day->isNotEmpty()) {
                return $this->pick($d, $day, MatchResult::BY_PATIENT_ID, 'Número de expediente y fecha del estudio', $byId->id);
            }
            $near = $this->studiesNear($byId->id, $d->studyDate);

            return $near->isNotEmpty()
                ? MatchResult::review(MatchResult::BY_PATIENT_ID, 'El paciente coincide, pero su estudio en el sistema es de otra fecha', $byId->id, $near->pluck('id'))
                : MatchResult::unmatched('El paciente coincide, pero no tiene estudios cerca de esa fecha', $byId->id);
        }

        // 2) Nombre + fecha de nacimiento.
        if ($name !== [] && $d->birthDate !== null) {
            $result = $this->byNameAndBirthDate($d, $name);
            if ($result) {
                return $result;
            }
        }

        // 3) Nombre + fecha del estudio (con candados): nunca se liga solo.
        $byName = $name !== [] ? $this->sameNameOnDay($d, $name) : collect();

        // El número del DICOM es de un expediente con otro nombre (¿error de dedo?): a la bandeja con las
        // dos opciones, los estudios de ese expediente y los de quien se llama igual.
        if ($byId) {
            $candidates = $this->studiesOn($byId->id, $d->studyDate)->pluck('id')->merge($byName->flatten()->pluck('id'));

            return $candidates->isNotEmpty()
                ? MatchResult::review(MatchResult::BY_PATIENT_ID, 'El número de expediente del DICOM es de una persona con otro nombre', $byId->id, $candidates)
                : MatchResult::unmatched('El número de expediente del DICOM es de una persona con otro nombre', $byId->id);
        }

        if ($byName->count() > 1) {
            return MatchResult::review(MatchResult::BY_NAME_DATE, 'Varios pacientes con ese nombre tienen estudio ese día', null, $byName->flatten()->pluck('id'));
        }
        if ($byName->count() === 1) {
            return MatchResult::review(MatchResult::BY_NAME_DATE, 'Mismo nombre y fecha del estudio, sin número ni fecha de nacimiento que lo confirmen', (int) $byName->keys()->first(), $byName->first()->pluck('id'));
        }

        return MatchResult::unmatched('Sin coincidencia en el sistema');
    }

    private function byNameAndBirthDate(DicomStudyData $d, array $name): ?MatchResult
    {
        // Rango y no igualdad: en SQLite la fecha se guarda con hora; en MySQL (DATE) usa el índice igual.
        $patients = Patient::query()->whereBetween('birth_date', [$d->birthDate, $d->birthDate.' 23:59:59'])
            ->get(['id', 'first_name', 'paternal_last_name', 'maternal_last_name', 'birth_date'])
            ->filter(fn (Patient $p) => NameMatcher::agrees($name, NameMatcher::patientTokens($p)))
            ->map(fn (Patient $p) => Patient::currentIdFor((int) $p->id))->unique()->values();
        if ($patients->isEmpty()) {
            return null;
        }

        $withStudy = $patients->mapWithKeys(fn (int $id) => [$id => $this->studiesOn($id, $d->studyDate)])
            ->filter(fn (Collection $studies) => $studies->isNotEmpty());
        if ($withStudy->count() === 1) {
            $patientId = (int) $withStudy->keys()->first();

            return $this->pick($d, $withStudy->first(), MatchResult::BY_NAME_DOB, 'Nombre y fecha de nacimiento (el número del DICOM no coincide)', $patientId);
        }
        if ($withStudy->count() > 1) {
            return MatchResult::review(MatchResult::BY_NAME_DOB, 'Varios expedientes con el mismo nombre y fecha de nacimiento', null, $withStudy->flatten()->pluck('id'));
        }

        if ($patients->count() === 1) {
            $near = $this->studiesNear($patients->first(), $d->studyDate);

            return $near->isNotEmpty()
                ? MatchResult::review(MatchResult::BY_NAME_DOB, 'Nombre y fecha de nacimiento coinciden; el estudio en el sistema es de otra fecha', $patients->first(), $near->pluck('id'))
                : MatchResult::unmatched('Nombre y fecha de nacimiento coinciden, pero el paciente no tiene estudios cerca de esa fecha', $patients->first());
        }

        return null;
    }

    /**
     * Estudios de ese día cuyo paciente se llama igual, agrupados por paciente. Candado contra homónimos:
     * fuera quien tiene una fecha de nacimiento conocida y distinta a la del DICOM.
     *
     * @return Collection<int, Collection<int, Study>>
     */
    private function sameNameOnDay(DicomStudyData $d, array $name): Collection
    {
        return $this->dayQuery($d->studyDate)
            ->with('patient:id,first_name,paternal_last_name,maternal_last_name,birth_date')
            ->get()
            ->filter(function (Study $s) use ($d, $name) {
                $p = $s->patient;
                if (! $p || ! NameMatcher::agrees($name, NameMatcher::patientTokens($p))) {
                    return false;
                }
                $birth = $p->birth_date?->toDateString();

                return $d->birthDate === null || $birth === null || $birth === '1900-01-01' || $birth === $d->birthDate;
            })
            ->groupBy('patient_id');
    }

    /**
     * Escoge, entre los estudios del paciente ese día, los que corresponden a este DICOM.
     *
     * @param  Collection<int, Study>  $day
     */
    private function pick(DicomStudyData $d, Collection $day, string $matchedBy, string $note, int $patientId): MatchResult
    {
        $active = $day->reject(fn (Study $s) => $s->status === StudyStatus::CANCELADO);
        $pool = $active->isNotEmpty() ? $active : $day;

        $codes = DicomModalities::appCodes($d->modalities);
        if ($codes !== []) {
            $compatible = $pool->filter(fn (Study $s) => array_intersect($this->imagingCodes($s), $codes) !== []);
            if ($compatible->isEmpty()) {
                // Paquetes o servicios sin modalidad de imagen en el catálogo: valen si no hay otro.
                $compatible = $pool->filter(fn (Study $s) => $this->imagingCodes($s) === [] && ! $this->isLabOnly($s));
            }
            if ($compatible->isEmpty()) {
                return MatchResult::review($matchedBy, 'La modalidad del DICOM ('.implode('/', $d->modalities).') no coincide con los estudios de ese día', $patientId, $day->pluck('id'));
            }
            $pool = $compatible;
        }

        if ($pool->count() > 1) {
            $dicomWords = DicomModalities::descriptionTokens(implode(' ', [$d->description, ...$d->seriesDescriptions]));
            $mentioned = $pool->filter(fn (Study $s) => array_intersect(
                DicomModalities::descriptionTokens($s->studyTypes->pluck('name')->implode(' ')),
                $dicomWords,
            ) !== []);
            if ($mentioned->isNotEmpty()) {
                $pool = $mentioned;
            }
            if ($pool->count() > 1) {
                $note .= '; una sesión para '.$pool->count().' servicios del día';
            }
        }

        return MatchResult::linked($matchedBy, $note, $patientId, $pool->pluck('id')->all());
    }

    /** Expediente cuyo número es el PatientID del DICOM (siguiendo unificaciones), o null. */
    private function patientFromDicomId(?string $patientId): ?Patient
    {
        $id = $this->numericId($patientId);
        if ($id === null || ! Patient::whereKey($id)->exists()) {
            return null;
        }

        return Patient::find(Patient::currentIdFor($id), ['id', 'first_name', 'paternal_last_name', 'maternal_last_name', 'birth_date']);
    }

    /**
     * El número solo no basta: tiene que coincidir el nombre, o la fecha de nacimiento más alguna palabra
     * del nombre. Sin nombre en el DICOM, la fecha de nacimiento sola.
     */
    private function identityConfirmed(DicomStudyData $d, array $name, Patient $p): bool
    {
        $patientName = NameMatcher::patientTokens($p);
        if (NameMatcher::agrees($name, $patientName)) {
            return true;
        }
        $sameBirth = $d->birthDate !== null && $p->birth_date?->toDateString() === $d->birthDate;

        return $sameBirth && ($name === [] || NameMatcher::common($name, $patientName) >= 1);
    }

    private function numericId(?string $patientId): ?int
    {
        $v = trim((string) $patientId);

        return preg_match('/^\d{1,9}$/', $v) && (int) $v > 0 ? (int) $v : null;
    }

    /** @return Collection<int, Study> */
    private function studiesOn(int $patientId, string $date): Collection
    {
        return $this->dayQuery($date)->where('patient_id', $patientId)->get();
    }

    /** @return Collection<int, Study> */
    private function studiesNear(int $patientId, string $date): Collection
    {
        $from = \Carbon\CarbonImmutable::parse($date)->subDays(self::NEAR_DAYS)->startOfDay();
        $to = \Carbon\CarbonImmutable::parse($date)->addDays(self::NEAR_DAYS)->endOfDay();

        return Study::query()->where('patient_id', $patientId)
            ->when($this->branchId, fn ($q) => $q->where('branch_id', $this->branchId))
            ->whereBetween('study_date', [$from->toDateTimeString(), $to->toDateTimeString()])
            ->where('status', '!=', StudyStatus::CANCELADO->value)
            ->orderBy('study_date')->get(['id', 'patient_id', 'study_date', 'status']);
    }

    private function dayQuery(string $date): \Illuminate\Database\Eloquent\Builder
    {
        return Study::query()
            ->whereBetween('study_date', [$date.' 00:00:00', $date.' 23:59:59'])
            ->when($this->branchId, fn ($q) => $q->where('branch_id', $this->branchId))
            ->with(['studyTypes:id,name,modality_id', 'studyTypes.modality:id,code'])
            ->select(['id', 'patient_id', 'study_date', 'status']);
    }

    /** @return list<string> */
    private function imagingCodes(Study $s): array
    {
        $codes = $s->studyTypes->map(fn ($t) => strtoupper((string) $t->modality?->code))->filter()->unique()->all();

        return array_values(array_intersect($codes, DicomModalities::APP_IMAGING));
    }

    private function isLabOnly(Study $s): bool
    {
        $codes = $s->studyTypes->map(fn ($t) => strtoupper((string) $t->modality?->code))->filter()->unique()->values()->all();

        return $codes !== [] && array_diff($codes, ['LAB']) === [];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Un estudio del PACS (Orthanc) con la foto de sus etiquetas DICOM y el estado de su emparejamiento con
 * los estudios de la app. Lo escribe `rad:pacs-ligar` (App\Domain\Pacs\PacsLinker) y lo corrige el
 * personal en la bandeja de revisión. Nunca se escribe nada en Orthanc.
 */
class PacsStudy extends Model
{
    public const LINKED = 'linked';

    public const REVIEW = 'review';

    public const UNMATCHED = 'unmatched';

    public const IGNORED = 'ignored';

    protected $fillable = [
        'orthanc_id',
        'study_instance_uid',
        'dicom_patient_id',
        'dicom_patient_name',
        'dicom_birth_date',
        'study_date',
        'modalities',
        'description',
        'series_descriptions',
        'accession_number',
        'device_manufacturer',
        'device_model',
        'station_name',
        'device_serial',
        'source_aet',
        'equipment_id',
        'branch_id',
        'site_code',
        'series_count',
        'instances_count',
        'state',
        'matched_by',
        'match_note',
        'candidate_patient_id',
        'candidate_study_ids',
        'reviewed_by',
        'reviewed_at',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'dicom_birth_date' => 'date',
            'study_date' => 'date',
            'candidate_study_ids' => 'array',
            'reviewed_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    public function links(): HasMany
    {
        return $this->hasMany(PacsStudyLink::class);
    }

    /** Estudios de la app ligados (automáticos o confirmados por una persona). */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    /**
     * Lo que ve una persona en la bandeja: todo si ve todas las unidades; si no, los estudios de su
     * unidad y, si su unidad es la principal (o no hay principal marcada), también los que no tienen sede
     * segura (sin código o con un código que no es de ninguna unidad).
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->seesAllBranches()) {
            return $query;
        }
        $branchId = $user->branch_id ?? -1;
        // Sin unidad principal marcada (instalación vieja o de una sola unidad), todos revisan lo que no tiene sede.
        $isMain = $user->branch_id !== null && (Branch::whereKey($user->branch_id)->where('is_main', true)->exists()
            || ! Branch::where('is_main', true)->exists());

        return $query->where(fn ($q) => $q->where('branch_id', $branchId)->when($isMain, fn ($w) => $w->orWhereNull('branch_id')));
    }

    public function studies(): BelongsToMany
    {
        return $this->belongsToMany(Study::class, 'pacs_study_links')
            ->withPivot(['matched_by', 'status', 'linked_by'])
            ->withTimestamps();
    }

    public function candidatePatient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'candidate_patient_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** ¿Una persona ya decidió? Entonces el comando no vuelve a emparejarlo. */
    public function isHumanDecision(): bool
    {
        return $this->reviewed_at !== null;
    }

    /**
     * Todos los StudyInstanceUID de los estudios de un paciente: ligados desde el PACS o vinculados a mano
     * (`studies.pacs_study_uid`).
     *
     * @return \Illuminate\Support\Collection<int, string>
     */
    public static function uidsForPatient(?int $patientId): \Illuminate\Support\Collection
    {
        if (! $patientId) {
            return collect();
        }
        $linked = static::query()
            ->join('pacs_study_links', 'pacs_study_links.pacs_study_id', '=', 'pacs_studies.id')
            ->join('studies', 'studies.id', '=', 'pacs_study_links.study_id')
            ->where('studies.patient_id', $patientId)
            ->pluck('pacs_studies.study_instance_uid');
        $manual = Study::where('patient_id', $patientId)->whereNotNull('pacs_study_uid')->pluck('pacs_study_uid');

        return $linked->merge($manual)->unique()->values();
    }

    /** @return list<string> */
    public function modalityList(): array
    {
        return array_values(array_filter(explode('\\', (string) $this->modalities)));
    }
}

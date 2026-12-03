<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cola de reubicación de estudios DICOM en el PACS tras unificar o revertir. La aplicación NO toca
 * el PACS: deja aquí qué estudio (con su StudyInstanceUID intacto) debe quedar bajo qué expediente.
 */
class PacsRelocation extends Model
{
    public const PENDING = 'pendiente';
    public const DONE = 'hecha';
    public const CANCELLED = 'cancelada';

    protected $fillable = [
        'patient_merge_id',
        'study_id',
        'study_instance_uid',
        'from_patient_id',
        'to_patient_id',
        'direction',
        'status',
        'processed_at',
        'notes',
    ];

    protected function casts(): array
    {
        return ['processed_at' => 'datetime'];
    }

    public function merge(): BelongsTo
    {
        return $this->belongsTo(PatientMerge::class, 'patient_merge_id');
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }
}

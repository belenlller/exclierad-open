<?php

namespace App\Models;

use App\Support\Hemodialysis;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Hemodiálisis: esquema recurrente de un paciente (p. ej. L-Mi-V en el turno 1 del sillón 3, del 1 de
 * noviembre al 31 de enero). Al crearse genera sus sesiones (DialysisScheduler). No se edita: una
 * sesión suelta se mueve o se cancela sin tocar la serie, y el esquema se termina con motivo.
 */
class DialysisSchedule extends Model
{
    protected $fillable = [
        'patient_id', 'branch_id', 'station_id', 'study_type_id', 'payer_id', 'physician_id',
        'shift', 'weekdays', 'starts_on', 'ends_on', 'notes', 'created_by',
        'ended_at', 'ended_by', 'end_reason',
    ];

    protected function casts(): array
    {
        return [
            'weekdays' => 'array',
            'shift' => 'integer',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'ended_at' => 'datetime',
        ];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(DialysisStation::class, 'station_id');
    }

    public function studyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class);
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(Payer::class);
    }

    public function physician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'physician_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(DialysisSession::class);
    }

    /** «L-Mi-V · Turno 1 (07:30–11:30)». */
    public function label(): string
    {
        return Hemodialysis::weekdaysLabel($this->weekdays ?? []).' · '.Hemodialysis::shiftLabel($this->shift);
    }
}

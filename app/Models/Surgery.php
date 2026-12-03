<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cirugía programada (AgendaQX). Entidad independiente de Study; agenda en quirófanos.
 */
class Surgery extends Model
{
    protected $table = 'surgeries';

    /** Estados del ciclo de programación quirúrgica. */
    public const STATUSES = ['por_confirmar', 'confirmada', 'programada', 'en_sala', 'en_curso', 'recuperacion', 'finalizada', 'cancelada', 'reprogramada'];
    public const PRIORITIES = ['electiva', 'urgente'];

    protected $fillable = [
        'study_id',
        'branch_id', 'operating_room_id', 'patient_id', 'surgeon_id', 'assistant_surgeon_id',
        'anesthesiologist_id', 'instrumentista_id', 'circulante_id', 'payer_id',
        'scheduled_start', 'scheduled_end', 'estimated_minutes', 'status', 'priority',
        'asa', 'diagnosis_pre', 'procedure_planned', 'laterality', 'anesthesia_type',
        'requirements', 'cancellation_reason', 'notes', 'created_by',
        'entered_room_at', 'anesthesia_start', 'incision_at', 'closure_at', 'exit_at',
        'confirmed_at', 'confirmed_by', 'patient_arrived_at', 'fasting_confirmed', 'financial_ok',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_start' => 'datetime',
            'scheduled_end' => 'datetime',
            'estimated_minutes' => 'integer',
            'requirements' => 'array',
            'entered_room_at' => 'datetime',
            'anesthesia_start' => 'datetime',
            'incision_at' => 'datetime',
            'closure_at' => 'datetime',
            'exit_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'patient_arrived_at' => 'datetime',
            'fasting_confirmed' => 'boolean',
            'financial_ok' => 'boolean',
        ];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function operatingRoom(): BelongsTo
    {
        return $this->belongsTo(OperatingRoom::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function surgeon(): BelongsTo
    {
        return $this->belongsTo(Surgeon::class, 'surgeon_id');
    }

    public function assistantSurgeon(): BelongsTo
    {
        return $this->belongsTo(Surgeon::class, 'assistant_surgeon_id');
    }

    public function anesthesiologist(): BelongsTo
    {
        return $this->belongsTo(Anesthesiologist::class, 'anesthesiologist_id');
    }

    public function instrumentista(): BelongsTo
    {
        return $this->belongsTo(Nurse::class, 'instrumentista_id');
    }

    public function circulante(): BelongsTo
    {
        return $this->belongsTo(Nurse::class, 'circulante_id');
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(Payer::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

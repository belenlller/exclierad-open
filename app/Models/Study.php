<?php

namespace App\Models;

use App\Enums\BranchModule;
use App\Enums\StudyStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class Study extends Model
{
    use HasFactory;
    use Concerns\HasLegacyData;

    protected $fillable = [
        'patient_id',
        'pacs_study_uid',
        'branch_id',
        'equipment_id',
        'payer_id',
        'doctor_id',
        'technician_id',
        'radiologist_id',
        'study_date',
        'scheduled_end',
        'status',
        'placeholder_reason',
        'notes',
        'delivered_to',
        'delivered_at',
        'cancel_reason',
        'cancelled_at',
        'cancelled_by',
        // Flujo de sala (WorkflowStage, ExamProgress) y agenda por grupo o serie.
        'admitted_at',
        'exam_started_at',
        'exam_completed_at',
        'deferred_at',
        'deferred_reason',
        'priority',
        'appointment_group',
        'group_index',
        'protocol_checks',
    ];

    protected static function booted(): void
    {
        // Hemodiálisis: si la fecha del estudio cambia fuera del tablero (p. ej. al guardar en la lista
        // de trabajo), la sesión la sigue para que el tablero no muestre otro día.
        static::updated(function (Study $study) {
            if ($study->wasChanged('study_date') && $study->study_date) {
                DialysisSession::where('study_id', $study->id)
                    ->where('session_date', '!=', $study->study_date->toDateString())
                    ->update(['session_date' => $study->study_date->toDateString()]);
            }
        });

        // Imágenes por sede (ImagingScope memoriza las sedes de cada UID): un UID principal nuevo o una
        // sede distinta cambian quién ve esas imágenes.
        static::created(fn (Study $study) => \App\Support\ImagingScope::forgetUid($study->pacs_study_uid));
        static::updated(function (Study $study) {
            if ($study->wasChanged('branch_id')) {
                \App\Support\ImagingScope::forgetUid($study->getOriginal('pacs_study_uid'), ...$study->pacsUids());
            } elseif ($study->wasChanged('pacs_study_uid')) {
                \App\Support\ImagingScope::forgetUid($study->getOriginal('pacs_study_uid'), $study->pacs_study_uid);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'study_date' => 'datetime',
            'scheduled_end' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'admitted_at' => 'datetime',
            'exam_started_at' => 'datetime',
            'exam_completed_at' => 'datetime',
            'deferred_at' => 'datetime',
            'protocol_checks' => 'array',
            'status' => StudyStatus::class,
        ];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** ¿Sus resultados salen a los pacientes? Depende del módulo PORTAL de su unidad (BranchModule). */
    public function portalEnabled(): bool
    {
        return BranchModule::PORTAL->availableInInstance()
            && ! in_array((int) $this->branch_id, Branch::portalBlockedIds(), true);
    }

    /** Estudios cuya unidad tiene el portal de resultados encendido. */
    public function scopePortalVisible(Builder $query): Builder
    {
        if (! BranchModule::PORTAL->availableInInstance()) {
            return $query->whereRaw('1 = 0');
        }
        $blocked = Branch::portalBlockedIds();

        return $blocked === [] ? $query : $query->whereNotIn($query->qualifyColumn('branch_id'), $blocked);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(Payer::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    public function technician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'technician_id');
    }

    public function radiologist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'radiologist_id');
    }

    public function studyTypes(): BelongsToMany
    {
        return $this->belongsToMany(StudyType::class, 'study_study_type');
    }

    /** Notas por etapa (cita, admisión, ejecución, observación), de la más vieja a la más nueva. */
    public function stageNotes(): HasMany
    {
        return $this->hasMany(StudyNote::class)->orderBy('created_at')->orderBy('id');
    }

    /** Etapa visible en la sala (cédula 80). */
    public function workflowStage(): \App\Enums\WorkflowStage
    {
        return \App\Enums\WorkflowStage::for($this);
    }

    public function costs(): HasMany
    {
        return $this->hasMany(StudyCost::class);
    }

    public function interpretations(): HasMany
    {
        return $this->hasMany(Interpretation::class);
    }

    /** Textos preliminares del técnico o Recepción (PA-14); no son interpretaciones. */
    public function preliminaries(): HasMany
    {
        return $this->hasMany(InterpretationPreliminary::class);
    }

    /**
     * Servicios que llevan su propia interpretación, en el orden del estudio (el sistema anterior
     * hacía un reporte por servicio): los interpretables del estudio más los que ya tienen una
     * interpretación oficial vigente (p. ej. importada con un servicio que no quedó en el estudio).
     *
     * @return Collection<int, StudyType>
     */
    public function reportTypes(): Collection
    {
        $withReport = $this->interpretations
            ->filter(fn (Interpretation $i) => $i->kind !== 'practica' && $i->is_current)
            ->map(fn (Interpretation $i) => $i->studyType)
            ->filter();

        return $this->studyTypes->where('is_interpretable', true)->concat($withReport)->unique('id')->values();
    }

    /** Pestañas de la estación médica ({id, name}); si ningún servicio es interpretable, todos los del estudio. */
    protected function reportServices(): Attribute
    {
        return Attribute::get(function () {
            $types = $this->reportTypes();

            return ($types->isEmpty() ? $this->studyTypes : $types)
                ->map(fn (StudyType $t) => ['id' => $t->id, 'name' => $t->name])
                ->values()
                ->all();
        });
    }

    public function images(): HasMany
    {
        return $this->hasMany(StudyImage::class);
    }

    /**
     * Órdenes de solicitud adjuntas (tab Solicitud): `clinical_files` del expediente acotados a
     * este estudio con kind solicitud.
     */
    public function requestFiles(): HasMany
    {
        return $this->hasMany(ClinicalFile::class)
            ->where('kind', ClinicalFile::KIND_SOLICITUD)
            ->latest('id');
    }

    /** Cobros VIGENTES del estudio: uno cancelado ya no lo cuenta como pagado. */
    public function payments(): BelongsToMany
    {
        return $this->belongsToMany(Payment::class, 'payment_study')->whereNull('payments.cancelled_at');
    }

    /** Todos los cobros, también los cancelados (historial). */
    public function allPayments(): BelongsToMany
    {
        return $this->belongsToMany(Payment::class, 'payment_study');
    }

    /** Facturas (CFDI) que incluyen este estudio (pivot invoice_study). Para el indicador facturado/no. */
    public function invoices(): BelongsToMany
    {
        return $this->belongsToMany(Invoice::class, 'invoice_study');
    }

    public function resultTokens(): HasMany
    {
        return $this->hasMany(ResultToken::class);
    }

    public function anesthesiaRecord()
    {
        return $this->hasOne(AnesthesiaRecord::class);
    }

    public function surgicalChecklist()
    {
        return $this->hasOne(SurgicalChecklist::class);
    }

    public function consentForms(): HasMany
    {
        return $this->hasMany(ConsentForm::class);
    }

    public function diagnoses(): HasMany
    {
        return $this->hasMany(StudyDiagnosis::class);
    }

    public function bedAssignments(): HasMany
    {
        return $this->hasMany(BedAssignment::class);
    }

    public function currentBedAssignment()
    {
        return $this->hasOne(BedAssignment::class)->whereNull('released_at')->latestOfMany('assigned_at');
    }

    public function surgicalNote()
    {
        return $this->hasOne(SurgicalNote::class);
    }

    public function clinicalNotes(): HasMany
    {
        return $this->hasMany(ClinicalNote::class);
    }

    public function prescriptions(): HasMany
    {
        return $this->hasMany(Prescription::class);
    }

    /** Cirugía ligada (si el estudio nació de AgendaQX). */
    public function surgery(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Surgery::class);
    }

    /** Kárdex de Enfermería (hoja de administración de medicamentos). */
    public function kardex(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(NursingKardex::class);
    }

    public function materialConsumptions(): HasMany
    {
        return $this->hasMany(StudyMaterialConsumption::class);
    }

    public function nursingRecords(): HasMany
    {
        return $this->hasMany(NursingRecord::class);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    /** Biopsias: caso del procedimiento intervencionista (si el tipo de estudio lo es). */
    public function biopsyProcedure(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(BiopsyProcedure::class);
    }

    /** Hemodiálisis: turno, puesto y lugar en la serie (si el estudio es una sesión agendada aquí). */
    public function dialysisSession(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(DialysisSession::class);
    }

    /** Hemodiálisis: notas de sesión (todas las versiones). */
    public function hemodialysisNotes(): HasMany
    {
        return $this->hasMany(HemodialysisNote::class)->orderByDesc('version');
    }

    /** Hemodiálisis: nota de sesión vigente. */
    public function currentHemodialysisNote(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(HemodialysisNote::class)->where('is_current', true);
    }

    /** Hemodiálisis: sesiones agendadas en el módulo o importadas (con un tipo de estudio de sesión). */
    public function scopeDialysisSessions(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereHas('dialysisSession')
            ->orWhereHas('studyTypes', fn ($t) => \App\Support\Hemodialysis::sessionTypeScope($t)));
    }

    /** Biopsias: estudios con al menos un tipo intervencionista. */
    public function scopeInterventional(Builder $query): Builder
    {
        return $query->whereHas('studyTypes', fn ($q) => $q->where('is_interventional', true));
    }

    // Dynamic Financial Accessors (Eliminating Legacy Dead Cache Flags)
    
    public function totalPrice(): float
    {
        return (float) $this->costs->sum('price');
    }

    public function totalPaid(): float
    {
        return (float) $this->payments->sum('total');
    }

    public function isPaid(): bool
    {
        // Verdad del cobro: existe un cobro VIGENTE (los cancelados no cuentan; ver payments()).
        return $this->payments->isNotEmpty();
    }

    public function scopeStatus(Builder $query, StudyStatus $status): Builder
    {
        return $query->where('status', $status->value);
    }

    /**
     * Trabajo vivo (BX-21): registrado desde la fecha de arranque de la instalación. Lo creado antes
     * (pruebas, capacitación o captura previa a la puesta en marcha) sigue en listas y búsquedas, pero
     * no cuenta como pendiente en el tablero. Sin fecha de arranque, todo es trabajo vivo.
     */
    public function scopeTrabajoVivo(Builder $query): Builder
    {
        if ($desde = self::fechaArranque()) {
            $query->where($query->qualifyColumn('created_at'), '>=', $desde);
        }

        return $query;
    }

    /** Inicio del día de arranque (config app.fecha_arranque, env FECHA_ARRANQUE); null si no hay. */
    public static function fechaArranque(): ?\Carbon\CarbonImmutable
    {
        $fecha = trim((string) config('app.fecha_arranque'));

        return $fecha === '' ? null : \Carbon\CarbonImmutable::parse($fecha)->startOfDay();
    }

    // ── PACS (Orthanc): ligas que escribe `rad:pacs-ligar` o el personal en la bandeja ──

    public function pacsLinks(): HasMany
    {
        return $this->hasMany(PacsStudyLink::class);
    }

    public function pacsStudies(): BelongsToMany
    {
        return $this->belongsToMany(PacsStudy::class, 'pacs_study_links')
            ->withPivot(['matched_by', 'status', 'linked_by'])
            ->withTimestamps();
    }

    /**
     * Estudios que tienen ese StudyInstanceUID: el principal (`pacs_study_uid`, que también puede venir
     * de una vinculación a mano) o cualquiera de sus ligas del PACS.
     */
    public function scopeWithPacsUid(Builder $query, string $uid): Builder
    {
        return $query->where(fn ($q) => $q->where('pacs_study_uid', $uid)
            ->orWhereHas('pacsStudies', fn ($p) => $p->where('study_instance_uid', $uid)));
    }

    /**
     * Todos los StudyInstanceUID de este estudio: el principal primero y luego los de sus ligas, de la
     * más antigua a la más nueva. Vacío si no tiene imágenes en el PACS.
     *
     * @return list<string>
     */
    public function pacsUids(): array
    {
        $linked = $this->pacsStudies()
            ->orderBy('pacs_studies.study_date')->orderBy('pacs_studies.id')
            ->pluck('pacs_studies.study_instance_uid')->all();

        return array_values(array_unique(array_filter([$this->pacs_study_uid, ...$linked])));
    }
}

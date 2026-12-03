<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Nota de sesión de hemodiálisis (NOM-004), una vigente por estudio.
 *
 * Dos partes con su propia firma:
 *  - ENFERMERÍA (acceso, pesos, prescripción, signos pre/intra/post, incidencias): la firma de
 *    enfermería la congela.
 *  - MÉDICO (evolución, indicaciones, pronóstico): la firma del médico cierra la nota completa y la
 *    sella (DocumentSealService). Solo se firma después de la de enfermería.
 *
 * Lo firmado no se edita en sitio: corregir crea la versión siguiente (sin firmas) y la anterior
 * sale de vigencia con is_current = NULL (nunca false), como las interpretaciones.
 */
class HemodialysisNote extends Model
{
    public const ACCESS_TYPES = [
        'fav' => 'Fístula arteriovenosa',
        'injerto' => 'Injerto arteriovenoso',
        'cvc_tunelizado' => 'Catéter venoso central tunelizado',
        'cvc_temporal' => 'Catéter venoso central temporal',
    ];

    public const ANTICOAGULATION = [
        'hnf' => 'Heparina no fraccionada',
        'hbpm' => 'Heparina de bajo peso molecular',
        'sin' => 'Sin anticoagulación',
    ];

    public const INCIDENTS = [
        'hipotension' => 'Hipotensión',
        'hipertension' => 'Hipertensión',
        'calambres' => 'Calambres',
        'nausea_vomito' => 'Náusea o vómito',
        'cefalea' => 'Cefalea',
        'fiebre_escalofrio' => 'Fiebre o escalofrío',
        'dolor_toracico' => 'Dolor torácico',
        'coagulacion_circuito' => 'Coagulación del circuito',
        'sangrado_acceso' => 'Sangrado del acceso',
        'disfuncion_acceso' => 'Disfunción del acceso',
        'suspension' => 'Sesión suspendida o acortada',
    ];

    /** Parte de enfermería: la congela su firma. */
    public const NURSING_FIELDS = [
        'access_type', 'access_site', 'access_notes',
        'dry_weight_kg', 'previous_post_weight_kg', 'pre_weight_kg', 'post_weight_kg',
        'prescribed_minutes', 'qb_ml_min', 'qd_ml_min', 'uf_goal_ml', 'dialysate_temp_c', 'conductivity_ms',
        'bicarbonate_mmol', 'dialysate', 'filter', 'filter_reuse',
        'anticoagulation', 'heparin_initial_ui', 'heparin_maintenance_ui', 'heparin_prestop_min',
        'pre_bp_sys', 'pre_bp_dia', 'pre_hr', 'pre_temp_c', 'pre_spo2', 'capillary_glucose',
        'started_at', 'ended_at', 'actual_minutes', 'uf_real_ml', 'intra_controls',
        'post_bp_sys', 'post_bp_dia', 'post_hr', 'post_temp_c',
        'incidents', 'incident_notes', 'nursing_notes',
    ];

    /** Parte médica: la congela la firma del médico (que cierra la nota). */
    public const MEDICAL_FIELDS = ['medical_evolution', 'medical_plan', 'prognosis'];

    /** Lo mínimo para que enfermería firme: la sesión quedó documentada de principio a fin. */
    public const REQUIRED_FOR_NURSE = [
        'access_type', 'pre_weight_kg', 'post_weight_kg', 'prescribed_minutes', 'actual_minutes',
        'qb_ml_min', 'qd_ml_min', 'uf_real_ml', 'filter', 'anticoagulation',
        'pre_bp_sys', 'pre_bp_dia', 'pre_hr', 'post_bp_sys', 'post_bp_dia', 'post_hr',
    ];

    /** Lo que se toma de la nota anterior del paciente para empezar una nueva (prescripción vigente). */
    public const CARRY_OVER = [
        'access_type', 'access_site', 'dry_weight_kg', 'prescribed_minutes', 'qb_ml_min', 'qd_ml_min',
        'dialysate_temp_c', 'conductivity_ms', 'bicarbonate_mmol', 'dialysate', 'filter',
        'anticoagulation', 'heparin_initial_ui', 'heparin_maintenance_ui', 'heparin_prestop_min',
    ];

    /** Nombres legibles (mensajes de validación y pantalla). */
    public const LABELS = [
        'access_type' => 'tipo de acceso vascular',
        'access_site' => 'sitio del acceso',
        'access_notes' => 'estado del acceso',
        'dry_weight_kg' => 'peso seco',
        'previous_post_weight_kg' => 'peso postdiálisis previo',
        'pre_weight_kg' => 'peso prediálisis',
        'post_weight_kg' => 'peso postdiálisis',
        'prescribed_minutes' => 'tiempo prescrito',
        'qb_ml_min' => 'flujo sanguíneo (QB)',
        'qd_ml_min' => 'flujo del dializante (QD)',
        'uf_goal_ml' => 'ultrafiltración programada',
        'dialysate_temp_c' => 'temperatura del dializante',
        'conductivity_ms' => 'conductividad',
        'bicarbonate_mmol' => 'bicarbonato',
        'dialysate' => 'concentrado (dializante)',
        'filter' => 'filtro (dializador)',
        'filter_reuse' => 'número de reúso del filtro',
        'anticoagulation' => 'anticoagulación',
        'heparin_initial_ui' => 'heparina inicial',
        'heparin_maintenance_ui' => 'heparina de mantenimiento',
        'heparin_prestop_min' => 'pre-stop de heparina',
        'pre_bp_sys' => 'TA sistólica inicial',
        'pre_bp_dia' => 'TA diastólica inicial',
        'pre_hr' => 'FC inicial',
        'pre_temp_c' => 'temperatura inicial',
        'pre_spo2' => 'SpO₂',
        'capillary_glucose' => 'glucemia capilar',
        'started_at' => 'hora de conexión',
        'ended_at' => 'hora de desconexión',
        'actual_minutes' => 'tiempo efectivo',
        'uf_real_ml' => 'ultrafiltración obtenida',
        'intra_controls' => 'controles intradiálisis',
        'post_bp_sys' => 'TA sistólica final',
        'post_bp_dia' => 'TA diastólica final',
        'post_hr' => 'FC final',
        'post_temp_c' => 'temperatura final',
        'incidents' => 'incidencias',
        'incident_notes' => 'detalle de las incidencias',
        'nursing_notes' => 'observaciones de enfermería',
        'medical_evolution' => 'evolución',
        'medical_plan' => 'indicaciones',
        'prognosis' => 'pronóstico',
    ];

    protected $fillable = [
        'study_id', 'version', 'is_current', 'user_id',
        ...self::NURSING_FIELDS, ...self::MEDICAL_FIELDS,
        'interdialytic_gain_kg', 'nurse_signed_by', 'nurse_signed_at', 'physician_signed_by', 'physician_signed_at',
        'correction_reason',
    ];

    protected function casts(): array
    {
        $ints = [
            'version', 'prescribed_minutes', 'qb_ml_min', 'qd_ml_min', 'uf_goal_ml', 'bicarbonate_mmol', 'filter_reuse',
            'heparin_initial_ui', 'heparin_maintenance_ui', 'heparin_prestop_min', 'pre_bp_sys', 'pre_bp_dia', 'pre_hr',
            'pre_spo2', 'capillary_glucose', 'actual_minutes', 'uf_real_ml', 'post_bp_sys', 'post_bp_dia', 'post_hr',
            'study_id', 'nurse_signed_by', 'physician_signed_by',
        ];

        return [
            ...array_fill_keys($ints, 'integer'),
            'dry_weight_kg' => 'decimal:2',
            'previous_post_weight_kg' => 'decimal:2',
            'pre_weight_kg' => 'decimal:2',
            'post_weight_kg' => 'decimal:2',
            'interdialytic_gain_kg' => 'decimal:2',
            'dialysate_temp_c' => 'decimal:1',
            'conductivity_ms' => 'decimal:1',
            'pre_temp_c' => 'decimal:1',
            'post_temp_c' => 'decimal:1',
            'intra_controls' => 'array',
            'incidents' => 'array',
            'nurse_signed_at' => 'datetime',
            'physician_signed_at' => 'datetime',
        ];
    }

    /**
     * Reglas de validación con los rangos fisiológicos y de máquina aceptados. Fuera de rango se
     * rechaza con el nombre del campo (lang/es); la pantalla muestra los mismos límites.
     */
    public static function rules(): array
    {
        $int = fn (int $min, int $max) => ['nullable', 'integer', "between:{$min},{$max}"];
        $num = fn (int|float $min, int|float $max) => ['nullable', 'numeric', "between:{$min},{$max}"];

        return [
            'access_type' => ['nullable', 'in:'.implode(',', array_keys(self::ACCESS_TYPES))],
            'access_site' => ['nullable', 'string', 'max:120'],
            'access_notes' => ['nullable', 'string', 'max:255'],
            'dry_weight_kg' => $num(20, 250),
            'previous_post_weight_kg' => $num(20, 250),
            'pre_weight_kg' => $num(20, 250),
            'post_weight_kg' => $num(20, 250),
            'prescribed_minutes' => $int(60, 360),
            'qb_ml_min' => $int(100, 600),
            'qd_ml_min' => $int(300, 1000),
            'uf_goal_ml' => $int(0, 6000),
            'dialysate_temp_c' => $num(34, 39),
            'conductivity_ms' => $num(12, 16),
            'bicarbonate_mmol' => $int(20, 40),
            'dialysate' => ['nullable', 'string', 'max:60'],
            'filter' => ['nullable', 'string', 'max:80'],
            'filter_reuse' => $int(0, 30),
            'anticoagulation' => ['nullable', 'in:'.implode(',', array_keys(self::ANTICOAGULATION))],
            'heparin_initial_ui' => $int(0, 10000),
            'heparin_maintenance_ui' => $int(0, 5000),
            'heparin_prestop_min' => $int(0, 120),
            'pre_bp_sys' => $int(50, 260),
            'pre_bp_dia' => $int(20, 160),
            'pre_hr' => $int(30, 200),
            'pre_temp_c' => $num(33, 42),
            'pre_spo2' => $int(50, 100),
            'capillary_glucose' => $int(20, 600),
            'started_at' => ['nullable', 'date_format:H:i'],
            'ended_at' => ['nullable', 'date_format:H:i'],
            'actual_minutes' => $int(0, 360),
            'uf_real_ml' => $int(0, 6000),
            'intra_controls' => ['nullable', 'array', 'max:12'],
            'intra_controls.*.hora' => ['required', 'date_format:H:i'],
            'intra_controls.*.ta_sys' => $int(50, 260),
            'intra_controls.*.ta_dia' => $int(20, 160),
            'intra_controls.*.fc' => $int(30, 200),
            'intra_controls.*.qb' => $int(0, 600),
            'intra_controls.*.pv' => $int(0, 500),
            'intra_controls.*.nota' => ['nullable', 'string', 'max:200'],
            'post_bp_sys' => $int(50, 260),
            'post_bp_dia' => $int(20, 160),
            'post_hr' => $int(30, 200),
            'post_temp_c' => $num(33, 42),
            'incidents' => ['nullable', 'array'],
            'incidents.*' => ['in:'.implode(',', array_keys(self::INCIDENTS))],
            'incident_notes' => ['nullable', 'string', 'max:2000'],
            'nursing_notes' => ['nullable', 'string', 'max:4000'],
            'medical_evolution' => ['nullable', 'string', 'max:6000'],
            'medical_plan' => ['nullable', 'string', 'max:4000'],
            'prognosis' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** Límites para la pantalla: [campo => [min, max]] (los mismos de rules()). */
    public static function ranges(): array
    {
        $out = [];
        foreach (self::rules() as $field => $rules) {
            foreach ($rules as $rule) {
                if (is_string($rule) && str_starts_with($rule, 'between:')) {
                    $out[$field] = array_map('floatval', explode(',', substr($rule, 8)));
                }
            }
        }

        return $out;
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function nurseSigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'nurse_signed_by');
    }

    public function physicianSigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'physician_signed_by');
    }

    public function isNurseSigned(): bool
    {
        return $this->nurse_signed_at !== null;
    }

    /** Cerrada = firmada por el médico (sellada). */
    public function isClosed(): bool
    {
        return $this->physician_signed_at !== null;
    }

    /** borrador / firmada_enfermeria / cerrada. */
    public function state(): string
    {
        return match (true) {
            $this->isClosed() => 'cerrada',
            $this->isNurseSigned() => 'firmada_enfermeria',
            default => 'borrador',
        };
    }

    public static function stateLabel(?string $state): string
    {
        return match ($state) {
            'cerrada' => 'Cerrada (firma médica)',
            'firmada_enfermeria' => 'Firmada por enfermería',
            'borrador' => 'Borrador',
            'anterior' => 'Nota previa',
            default => 'Sin nota',
        };
    }

    /** Campos que faltan para la firma de enfermería, con su nombre legible. */
    public function missingForNurse(): array
    {
        return collect(self::REQUIRED_FOR_NURSE)
            ->filter(fn ($f) => $this->{$f} === null || $this->{$f} === '')
            ->map(fn ($f) => self::LABELS[$f])
            ->values()->all();
    }

    /**
     * Payload sellado al cerrar (SealVerifier::PAYLOAD_KEYS). Sin marcas de tiempo: la base las
     * guarda sin microsegundos y el hash no se podría verificar después.
     */
    public function sealPayload(): array
    {
        return $this->only(['study_id', 'version', ...self::NURSING_FIELDS, ...self::MEDICAL_FIELDS,
            'interdialytic_gain_kg', 'nurse_signed_by', 'physician_signed_by']);
    }
}

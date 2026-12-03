<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Correlación radio-patológica firmada por el radiólogo. Documento clínico: se sella al firmarse
 * y no se edita; corregirla crea una versión nueva (is_current = NULL en la anterior).
 * Regla: discordante o no diagnóstica exige recomendar rebiopsia o revisión.
 */
class RadpathCorrelation extends Model
{
    public const CONCORDANCE = [
        'concordante' => 'Concordante',
        'discordante' => 'Discordante',
        'no_diagnostica' => 'No diagnóstica',
    ];

    public const RECOMMENDATIONS = [
        'alta' => 'Alta (regresa a tamizaje habitual)',
        'seguimiento_6m' => 'Seguimiento por imagen a 6 meses',
        'rebiopsia' => 'Rebiopsia',
        'revision' => 'Revisión de laminillas / segunda opinión',
        'cirugia' => 'Referencia a cirugía',
    ];

    /** Concordancias que obligan a rebiopsia o revisión. */
    public const NEEDS_ACTION = ['discordante', 'no_diagnostica'];

    public const ACTION_RECOMMENDATIONS = ['rebiopsia', 'revision'];

    /** Plazo por defecto (días) de la recomendación cuando el radiólogo no fija fecha. */
    public const DEFAULT_DUE_DAYS = [
        'seguimiento_6m' => 182,
        'rebiopsia' => 30,
        'revision' => 30,
        'cirugia' => 30,
    ];

    /** Llaves que se sellan (DocumentSealService) al firmar. */
    public const SEAL_KEYS = [
        'biopsy_procedure_id', 'pathology_result_id', 'concordance', 'final_category',
        'recommendation', 'rationale', 'follow_up_due_on', 'signed_by', 'version',
    ];

    protected $fillable = [
        'biopsy_procedure_id', 'pathology_result_id', 'concordance', 'final_category', 'recommendation',
        'rationale', 'follow_up_due_on', 'signed_by', 'signed_at', 'is_current', 'version',
    ];

    protected function casts(): array
    {
        return ['follow_up_due_on' => 'date:Y-m-d', 'signed_at' => 'datetime', 'version' => 'integer'];
    }

    public function procedure(): BelongsTo
    {
        return $this->belongsTo(BiopsyProcedure::class, 'biopsy_procedure_id');
    }

    public function result(): BelongsTo
    {
        return $this->belongsTo(PathologyResult::class, 'pathology_result_id');
    }

    public function signer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by');
    }

    /** Payload canónico del sello (fecha como texto: el hash no depende del cast). */
    public function sealPayload(): array
    {
        $payload = $this->only(self::SEAL_KEYS);
        $payload['follow_up_due_on'] = $this->follow_up_due_on?->toDateString();

        return $payload;
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Muestra rotulada (frasco o laminilla). Código único BX-<año>-<consecutivo>-<n>, que va en la
 * etiqueta con QR y en la hoja de envío. Solo se registra con la pausa de seguridad completa.
 * Registrada por error se ANULA (voided_at + motivo), nunca se borra; su código no se reutiliza.
 */
class BiopsySpecimen extends Model
{
    public const FIXATIVES = [
        'formol_10' => 'Formol al 10 %',
        'alcohol' => 'Alcohol al 96 %',
        'laminilla' => 'Laminilla (extendido)',
        'citologia_liquida' => 'Medio de citología líquida',
        'fresco' => 'En fresco (solución salina)',
    ];

    protected $fillable = [
        'biopsy_procedure_id', 'pathology_shipment_id', 'sequence', 'code', 'fixative', 'site',
        'laterality', 'cores', 'description', 'collected_by', 'collected_at',
        'voided_at', 'voided_by', 'void_reason',
    ];

    protected function casts(): array
    {
        return ['collected_at' => 'datetime', 'voided_at' => 'datetime', 'sequence' => 'integer', 'cores' => 'integer'];
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    /** Muestras vigentes (no anuladas): las únicas que cuentan para envío, etapa y tablero. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('voided_at');
    }

    /**
     * ¿Hay un resultado de patología VIGENTE para el envío de esta muestra? Entonces ya no se anula:
     * el resultado se refiere a ella (si no corresponde, se corrige el resultado, no la muestra).
     */
    public function hasCurrentResult(?PathologyResult $current = null): bool
    {
        if ($this->pathology_shipment_id === null) {
            return false;
        }
        $current ??= PathologyResult::where('biopsy_procedure_id', $this->biopsy_procedure_id)->where('is_current', true)->first();

        return $current !== null && (int) $current->pathology_shipment_id === (int) $this->pathology_shipment_id;
    }

    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function procedure(): BelongsTo
    {
        return $this->belongsTo(BiopsyProcedure::class, 'biopsy_procedure_id');
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(PathologyShipment::class, 'pathology_shipment_id');
    }

    public function collector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collected_by');
    }
}

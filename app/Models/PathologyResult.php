<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Resultado histopatológico capturado del reporte del laboratorio. No se edita: una corrección
 * (adenda del patólogo o error de captura) crea una versión nueva; la anterior queda con
 * is_current = NULL (nunca false: rompería el unique en silencio).
 */
class PathologyResult extends Model
{
    public const CATEGORIES = [
        'no_diagnostico' => 'No diagnóstico / insuficiente',
        'benigno' => 'Benigno',
        'atipico' => 'Atípico / potencial incierto',
        'sospechoso' => 'Sospechoso de malignidad',
        'maligno' => 'Maligno',
    ];

    /** Tono del badge por categoría (estado, no decoración). */
    public const CATEGORY_TONES = [
        'no_diagnostico' => 'neutral',
        'benigno' => 'emerald',
        'atipico' => 'amber',
        'sospechoso' => 'amber',
        'maligno' => 'rose',
    ];

    protected $fillable = [
        'biopsy_procedure_id', 'pathology_shipment_id', 'diagnosis', 'category', 'pathologist_name',
        'lab_report_number', 'reported_on', 'received_at', 'clinical_file_id', 'recorded_by',
        'is_current', 'version',
    ];

    protected function casts(): array
    {
        return ['reported_on' => 'date', 'received_at' => 'datetime', 'version' => 'integer'];
    }

    public function procedure(): BelongsTo
    {
        return $this->belongsTo(BiopsyProcedure::class, 'biopsy_procedure_id');
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(PathologyShipment::class, 'pathology_shipment_id');
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(ClinicalFile::class, 'clinical_file_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}

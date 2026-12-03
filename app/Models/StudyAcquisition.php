<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Documentación de la adquisición de un estudio (matriz 2, renglones 47 y 48). */
class StudyAcquisition extends Model
{
    /** Campos que se capturan a mano o se importan, con su etiqueta. */
    public const FIELDS = [
        'kvp' => 'Tensión del tubo (kV)',
        'tube_current_ma' => 'Corriente del tubo (mA)',
        'exposure_mas' => 'Exposición (mAs)',
        'entrance_dose_mgy' => 'Dosis incidente (mGy)',
        'skin_dose_mgy' => 'Dosis en piel (mGy)',
        'dap' => 'Producto dosis-área (dGy·cm²)',
        'ctdivol_mgy' => 'CTDIvol (mGy)',
        'dlp_mgycm' => 'DLP (mGy·cm)',
        'fluoro_time_s' => 'Tiempo de fluoroscopía (s)',
        'filter' => 'Filtro',
        'focal_spot' => 'Foco (mm)',
        'body_part' => 'Localización de la exploración',
        'mr_coils' => 'Bobinas (RM)',
        'mr_sequences' => 'Secuencias (RM)',
        'mr_weighting' => 'Ponderación (RM)',
        'transducer' => 'Transductor (US)',
        'sedation' => 'Sedación',
        'notes' => 'Notas de la adquisición',
    ];

    protected $fillable = [...self::KEYS, 'study_id', 'measurements', 'supplies', 'source', 'imported_at', 'updated_by', 'body_map', 'body_marks'];

    private const KEYS = ['kvp', 'tube_current_ma', 'exposure_mas', 'entrance_dose_mgy', 'skin_dose_mgy', 'dap', 'ctdivol_mgy', 'dlp_mgycm',
        'fluoro_time_s', 'filter', 'focal_spot', 'body_part', 'mr_coils', 'mr_sequences', 'mr_weighting', 'transducer', 'sedation', 'notes'];

    protected $casts = ['measurements' => 'array', 'supplies' => 'array', 'body_marks' => 'array', 'imported_at' => 'datetime'];

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Hemodiálisis: datos de agenda de una sesión. La sesión ES un estudio (estado, paciente, convenio,
 * cobro); aquí van el turno, el puesto y su lugar en la serie. `series_date` es la fecha original en
 * el esquema y nunca cambia; `session_date` es la vigente (cambia al mover la sesión).
 */
class DialysisSession extends Model
{
    protected $fillable = [
        'study_id', 'dialysis_schedule_id', 'series_date', 'session_date', 'shift', 'station_id',
        'moved_at', 'moved_by', 'move_reason',
    ];

    protected function casts(): array
    {
        return [
            // series_date y session_date van como texto 'Y-m-d' (sin cast de fecha): con el cast,
            // SQLite guardaría 'Y-m-d 00:00:00' y las búsquedas por día no coincidirían.
            'shift' => 'integer',
            'moved_at' => 'datetime',
        ];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(DialysisSchedule::class, 'dialysis_schedule_id');
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(DialysisStation::class, 'station_id');
    }

    public function mover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moved_by');
    }
}

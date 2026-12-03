<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Estadísticas agregadas del residente para gamificación (Hospital Escuela, Fase 3).
class ResidentStat extends Model
{
    protected $fillable = [
        'user_id', 'practices_count', 'graded_count', 'official_count',
        'grade_avg', 'best_grade', 'worst_grade', 'xp', 'level',
        'current_streak', 'longest_streak', 'last_activity_date', 'corrections_received',
    ];

    protected $casts = [
        'grade_avg' => 'float',
        'last_activity_date' => 'date',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Título del nivel actual (config-driven, alineado con ResidentStatsService::LEVELS). */
    public function levelTitle(): string
    {
        return \App\Services\ResidentStatsService::levelTitle($this->level);
    }
}

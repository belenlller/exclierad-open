<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cierre del corte de caja de un cajero en una fecha de cobro. Un cierre VIGENTE (`is_current`)
 * = corte cerrado. Lo crea App\Domain\Reports\CashCutService; reabrir solo lo marca como no
 * vigente (is_current NULL) con quién, cuándo y por qué: el historial de cierres se conserva.
 */
class CashCut extends Model
{
    public const TYPE_MANUAL = 'manual';
    public const TYPE_AUTO = 'auto';

    protected $fillable = [
        'user_id', 'branch_id', 'cut_date', 'closed_at', 'closed_by', 'close_type', 'totals',
        'is_current', 'reopened_at', 'reopened_by', 'reopen_reason',
    ];

    protected $casts = [
        'cut_date' => 'date',
        'closed_at' => 'datetime',
        'reopened_at' => 'datetime',
        'totals' => 'array',
        'is_current' => 'boolean',
    ];

    /** Solo los cierres vigentes (el corte está cerrado). */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->where('is_current', true);
    }

    public function reopenedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}

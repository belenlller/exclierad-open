<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Revisión diaria del carro rojo (checklist con caducidades + re-sellado). */
class CrashCartCheck extends Model
{
    protected $fillable = [
        'crash_cart_id', 'checked_by', 'check_date', 'items', 'all_ok',
        'new_seal_number', 'notes',
    ];

    protected function casts(): array
    {
        return ['check_date' => 'datetime', 'items' => 'array', 'all_ok' => 'boolean'];
    }

    public function cart(): BelongsTo
    {
        return $this->belongsTo(CrashCart::class, 'crash_cart_id');
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Motivo de descuento (catálogo gestionable por admin) usado en la pestaña de cobro.
 */
class DiscountReason extends Model
{
    protected $fillable = [
        'name',
        'active',
        'sort_order',
        'created_by',
    ];

    protected $casts = [
        'active' => 'boolean',
    ];

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Nombre visible, visibilidad y orden de una forma de pago (catálogo renombrable/ocultable).
 * La clave y su clase viven en App\Enums\PaymentMethod; ver App\Domain\Billing\PaymentMethodCatalog.
 */
class PaymentMethodSetting extends Model
{
    protected $fillable = ['method', 'label', 'active', 'sort_order'];

    protected $casts = [
        'active' => 'boolean',
        'sort_order' => 'integer',
    ];
}

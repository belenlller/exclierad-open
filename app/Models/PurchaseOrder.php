<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Orden de compra a proveedor (Inventarios). Al recibirse genera entradas de stock. */
class PurchaseOrder extends Model
{
    public const STATUSES = ['borrador', 'enviada', 'recibida', 'cancelada'];

    protected $fillable = [
        'folio', 'supplier_id', 'branch_id', 'status', 'order_date', 'expected_date',
        'total', 'notes', 'created_by', 'received_at', 'received_by',
    ];

    protected function casts(): array
    {
        return [
            'order_date' => 'date',
            'expected_date' => 'date',
            'received_at' => 'datetime',
            'total' => 'decimal:2',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

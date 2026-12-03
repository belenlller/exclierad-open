<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Payment extends Model
{
    use HasFactory;
    use Concerns\HasLegacyData;

    protected $fillable = [
        'branch_id',
        'collected_by',
        'payment_method',
        'card_last4',
        'card_bank',
        'reference',
        'subtotal',
        'tax',
        'discount_amount',
        'discount_type',
        'discount_reason_id',
        'total',
        'amount_tendered', // importe recibido (efectivo); NULL si no aplica
        'change_given',     // cambio entregado = max(0, tendered - total)
        'receipt_folio', // folio consecutivo global de la nota de venta (ReceiptFolioService)
        'billing_folio',
        'invoice_intent',       // intención de factura: 'PG', 'CD' o NULL (ver PaymentFiscalService)
        'is_drill',             // simulacro: no cuenta en el corte
        'discount_approved_by', // Administrador que aprobó un descuento > 10 %
        'notes',
        // Cancelación (PaymentCancellationService): el cobro no se borra, queda marcado.
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
        'cancel_authorized_by',
    ];

    protected $casts = [
        'subtotal' => 'decimal:2',
        'tax' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'total' => 'decimal:2',
        'amount_tendered' => 'decimal:2',
        'change_given' => 'decimal:2',
        'is_drill' => 'boolean',
        'cancelled_at' => 'datetime',
    ];

    /** ¿Cobro cancelado? No suma en el corte ni en reportes y su estudio vuelve a pendiente. */
    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    /** Cobros vigentes (no cancelados). */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('payments.cancelled_at');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function collectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collected_by');
    }

    public function studies(): BelongsToMany
    {
        return $this->belongsToMany(Study::class, 'payment_study');
    }

    public function categories(): HasMany
    {
        return $this->hasMany(PaymentCategory::class);
    }

    public function tenders(): HasMany
    {
        return $this->hasMany(PaymentTender::class);
    }

    public function incomeEntry(): HasOne
    {
        return $this->hasOne(IncomeEntry::class);
    }

    public function discountReason(): BelongsTo
    {
        return $this->belongsTo(DiscountReason::class);
    }

    public function discountApprovedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'discount_approved_by');
    }

    /** Bitácora append-only de cambios posteriores al cobro. */
    public function changeLogs(): HasMany
    {
        return $this->hasMany(PaymentChangeLog::class)->orderBy('id');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** Supervisor que autorizó la cancelación. */
    public function cancelAuthorizedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancel_authorized_by');
    }

    public function invoices(): BelongsToMany
    {
        return $this->belongsToMany(Invoice::class, 'invoice_payment')->withTimestamps();
    }
}

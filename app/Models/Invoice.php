<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Factura CFDI 4.0. Todo PUE (solo se factura lo ya pagado). type = normal | concentradora.
 * Documento fiscal INMUTABLE una vez timbrado (status=stamped); cancelar = flujo CFDI, nunca editar.
 */
class Invoice extends Model
{
    public const TYPE_NORMAL = 'normal';
    public const TYPE_CONCENTRADORA = 'concentradora';
    public const TYPE_GLOBAL = 'global'; // factura global de Público en General (CFDI 4.0 Información Global)

    public const STATUS_DRAFT = 'draft';
    public const STATUS_STAMPED = 'stamped';
    public const STATUS_CANCELED = 'canceled';
    public const STATUS_ERROR = 'error';

    protected $fillable = [
        'type',
        'emisor_id',
        'client_id',
        'payer_id',
        'branch_id',
        'series',
        'folio',
        'facturapi_invoice_id',
        'uuid',
        'status',
        'last_error',
        'subtotal',
        'tax',
        'total',
        'currency',
        'payment_form',
        'payment_method',
        'cfdi_use',
        'period_start',
        'period_end',
        'xml_path',
        'pdf_path',
        'stamped_at',
        'canceled_at',
        'cancellation_reason',
        'created_by',
    ];

    protected $casts = [
        'subtotal' => 'decimal:2',
        'tax' => 'decimal:2',
        'total' => 'decimal:2',
        'period_start' => 'date',
        'period_end' => 'date',
        'stamped_at' => 'datetime',
        'canceled_at' => 'datetime',
    ];

    public function emisor(): BelongsTo
    {
        return $this->belongsTo(Emisor::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(Payer::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Conceptos: estudios facturados, con snapshots fiscales en el pivot. */
    public function studies(): BelongsToMany
    {
        return $this->belongsToMany(Study::class, 'invoice_study')
            ->withPivot([
                'study_type_id', 'description', 'sat_product_key', 'sat_unit_key',
                'quantity', 'unit_price', 'amount', 'tax',
            ])
            ->withTimestamps();
    }

    /** Pagos que respaldan la factura (PUE). */
    public function payments(): BelongsToMany
    {
        return $this->belongsToMany(Payment::class, 'invoice_payment')->withTimestamps();
    }

    public function isStamped(): bool
    {
        return $this->status === self::STATUS_STAMPED;
    }
}

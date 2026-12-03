<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Cliente = receptor fiscal del CFDI. Cliente ≠ Paciente. Reutilizable (AXA/IMSS una vez).
 * - patient_id: si nació de un paciente (para prellenar datos no fiscales).
 * - payer_id: si es la entidad fiscal de una dependencia (catálogo payers).
 */
class Client extends Model
{
    protected $fillable = [
        'legal_name',
        'tax_id',
        'tax_system',
        'zip',
        'email',
        'default_cfdi_use',
        'patient_id',
        'payer_id',
        'facturapi_customer_id',
        'active',
        'created_by',
    ];

    protected $casts = [
        'active' => 'boolean',
    ];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(Payer::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}

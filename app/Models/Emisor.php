<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Emisor de CFDI = una organización de Facturapi (el centro, cada médico). Núcleo multi-emisor.
 * La llave secreta NUNCA vive aquí: solo `secret_key_ref` (referencia a Secret Manager).
 */
class Emisor extends Model
{
    protected $table = 'emisores';

    protected $fillable = [
        'name',
        'rfc',
        'razon_social',
        'regimen_fiscal',
        'codigo_postal',
        'calle',
        'num_ext',
        'num_int',
        'colonia',
        'municipio',
        'estado',
        'pais',
        'email',
        'telefono',
        'logo_path',
        'facturapi_organization_id',
        'secret_key_ref',
        'default_sat_product_key',
        'default_sat_unit_key',
        'default_cfdi_use',
        'default_payment_form',
        'series',
        'active',
    ];

    protected $casts = [
        'active' => 'boolean',
    ];

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Cliente servidor a servidor del nodo FHIR (p. ej. Exclie EMR). El secreto solo vive como hash: se
 * muestra una vez al crearlo o rotarlo (`php artisan fhir:cliente`).
 */
class FhirClient extends Model
{
    protected $fillable = ['name', 'client_id', 'secret_hash', 'allowed_ips', 'disabled_at', 'last_used_at'];

    protected $hidden = ['secret_hash'];

    protected $casts = [
        'allowed_ips' => 'array',
        'disabled_at' => 'datetime',
        'last_used_at' => 'datetime',
    ];

    public function tokens(): HasMany
    {
        return $this->hasMany(FhirAccessToken::class);
    }

    public static function newClientId(): string
    {
        return 'fhc_'.Str::lower(Str::random(24));
    }

    public static function newSecret(): string
    {
        return Str::random(48);
    }

    public function setSecret(string $plain): void
    {
        $this->secret_hash = Hash::make($plain);
    }

    public function secretMatches(string $plain): bool
    {
        return $plain !== '' && Hash::check($plain, (string) $this->secret_hash);
    }

    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    /** Sin lista = cualquier IP. Con lista: IP exacta o rango CIDR (IPv4/IPv6). */
    public function allowsIp(?string $ip): bool
    {
        $list = array_values(array_filter((array) $this->allowed_ips, fn ($v) => is_string($v) && $v !== ''));

        return $list === [] || ($ip !== null && IpUtils::checkIp($ip, $list));
    }
}

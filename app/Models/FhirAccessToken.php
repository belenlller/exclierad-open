<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Token Bearer opaco del nodo FHIR (15 min). En la base solo vive su SHA-256; el valor en claro solo
 * existe en la respuesta de /fhir/r4/oauth/token.
 */
class FhirAccessToken extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['fhir_client_id', 'token_hash', 'scope', 'expires_at', 'revoked_at'];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(FhirClient::class, 'fhir_client_id');
    }

    public static function hashToken(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /** Emite un token nuevo y devuelve [modelo, valor en claro]. */
    public static function issueFor(FhirClient $client): array
    {
        $plain = Str::random(64);
        $token = self::create([
            'fhir_client_id' => $client->id,
            'token_hash' => self::hashToken($plain),
            'scope' => (string) config('fhir.scope'),
            'expires_at' => now()->addSeconds((int) config('fhir.token_ttl_seconds', 900)),
        ]);

        return [$token, $plain];
    }

    public static function findValid(string $plain): ?self
    {
        if ($plain === '' || strlen($plain) > 256) {
            return null;
        }

        $token = self::where('token_hash', self::hashToken($plain))->first();

        return $token && $token->revoked_at === null && $token->expires_at->isFuture() ? $token : null;
    }
}

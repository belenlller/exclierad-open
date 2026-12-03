<?php

namespace App\Models;

use App\Support\PortalUrl;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Enlace de acceso al resultado de UN estudio (QR del PDF, correo, WhatsApp, ficha de recepción,
 * autoservicio). Semántica completa en docs/portal-resultados.md.
 *
 * - Opaco y aleatorio (`Str::random(40)`). En la base solo vive su SHA-256 (`token_hash`): el valor
 *   en claro existe en memoria justo al emitirlo (`plainToken()`, `url()`) y nunca se persiste. Por eso
 *   ya no se "reutiliza el vigente": cada emisión es un token nuevo.
 * - El hash y la caducidad nunca se editan en sitio (UPDATED_AT = null). Lo que cambia es su estado:
 *   uso, intentos fallidos del 2º factor, bloqueo y revocación.
 * - Por sí solo no da acceso: la apertura exige el 2º factor (fecha de nacimiento).
 * - UN SOLO USO (portal.token_single_use, encendido): el primer 2º factor correcto lo sella (`used_at`,
 *   atómico) y abre una sesión acotada; después el enlace ya no abre otra sesión (otro navegador,
 *   reenvío, captura del QR). Antes `used_at` se leía pero el enlace servía todo su TTL.
 */
class ResultToken extends Model
{
    public const UPDATED_AT = null;

    /** Vigencia por defecto (horas) de los enlaces emitidos por el staff: QR del PDF, correo, WhatsApp y ficha. */
    public const DEFAULT_TTL_HOURS = 72;

    /** Vigencia (horas) del magic-link que el paciente solicita por correo desde el portal (7 días). */
    public const SELF_SERVICE_TTL_HOURS = 168;

    /** Fallos del 2º factor que bloquean el token (contados en la base, no en la sesión). */
    public const MAX_FAILED_ATTEMPTS = 5;

    // Canal por el que se emitió (bitácora y vista del staff).
    public const CHANNEL_PDF = 'qr_pdf';
    public const CHANNEL_EMAIL = 'email';
    public const CHANNEL_WHATSAPP = 'whatsapp';
    public const CHANNEL_SELF_SERVICE = 'self_service';
    public const CHANNEL_FICHA = 'ficha';
    public const CHANNEL_STAFF = 'staff';

    protected $fillable = [
        'study_id',
        'token_hash',
        'channel',
        'issued_by_user_id',
        'expires_at',
    ];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
        'locked_at' => 'datetime',
        'last_used_at' => 'datetime',
        'revoked_at' => 'datetime',
        'failed_attempts' => 'integer',
        'use_count' => 'integer',
    ];

    /** Valor en claro: solo en memoria, recién emitido. */
    private ?string $plainToken = null;

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by_user_id');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by_user_id');
    }

    public static function hashToken(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /** Busca por el valor que trae la URL (se compara su hash; el valor en claro no está en la base). */
    public static function findByPlainToken(string $plain): ?self
    {
        if ($plain === '' || strlen($plain) > 128) {
            return null;
        }

        return self::where('token_hash', self::hashToken($plain))->first();
    }

    /**
     * Emite un token NUEVO para el estudio y lo deja en la bitácora (RESULT_TOKEN_ISSUED).
     * Mecanismo único de acceso tokenizado: QR del PDF, correo, WhatsApp, ficha y autoservicio.
     *
     * $notAfter acota la caducidad (el PDF que se descarga dentro de una sesión de enlace no alarga
     * el acceso más allá del enlace que la abrió).
     */
    public static function issueFor(
        Study $study,
        int $ttlHours = self::DEFAULT_TTL_HOURS,
        string $channel = self::CHANNEL_STAFF,
        ?CarbonInterface $notAfter = null,
    ): self {
        // Una unidad sin portal de resultados no emite enlaces (los llamadores avisan antes con su mensaje).
        if (! $study->portalEnabled()) {
            throw new \DomainException('La unidad de este estudio no tiene portal de resultados.');
        }
        $plain = Str::random(40);
        $expiresAt = now()->addHours($ttlHours);
        if ($notAfter !== null && $notAfter->lessThan($expiresAt)) {
            $expiresAt = $notAfter->copy();
        }
        $issuedBy = Auth::guard('web')->id();

        $token = self::create([
            'study_id' => $study->id,
            'token_hash' => self::hashToken($plain),
            'channel' => $channel,
            'issued_by_user_id' => $issuedBy,
            'expires_at' => $expiresAt,
        ]);
        $token->plainToken = $plain;

        AuditLog::create([
            'user_id' => $issuedBy,
            'action' => 'RESULT_TOKEN_ISSUED',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'model_type' => self::class,
            'model_id' => $token->id,
            'new_values' => ['channel' => $channel, 'expires_at' => $expiresAt->toIso8601String()],
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]);

        return $token;
    }

    /** El valor en claro, disponible solo en la instancia recién emitida. */
    public function plainToken(): string
    {
        if ($this->plainToken === null) {
            throw new \LogicException('El token en claro solo existe al emitirlo; en la base vive su hash.');
        }

        return $this->plainToken;
    }

    /** URL del portal (host de resultados) que abre este token. */
    public function url(): string
    {
        return PortalUrl::route('results.token', ['token' => $this->plainToken()]);
    }

    public function isExpired(): bool
    {
        return ! $this->expires_at->isFuture();
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }

    /**
     * Sigue respaldando la sesión que lo canjeó (y el visor que esa sesión abrió): no vencido, no revocado,
     * no bloqueado. Para ABRIR el enlace de nuevo hace falta además que no se haya usado (isRedeemable).
     */
    public function isValid(): bool
    {
        return ! $this->isRevoked() && ! $this->isLocked() && ! $this->isExpired();
    }

    /** ¿Ya se canjeó (2º factor superado al menos una vez)? */
    public function isUsed(): bool
    {
        return $this->used_at !== null;
    }

    /**
     * ¿El enlace todavía abre una sesión nueva? Vigente y, con `portal.token_single_use` (encendido por
     * omisión), sin canjear: el enlace es de UN SOLO USO. El paciente que vuelve después pide uno nuevo con
     * su correo o entra con su cuenta. Apagarlo regresa a «cada apertura pide otra vez el 2º factor».
     */
    public function isRedeemable(): bool
    {
        return $this->isValid() && (! config('portal.token_single_use', true) || ! $this->isUsed());
    }

    /**
     * Sella el canje de forma ATÓMICA (UPDATE … WHERE used_at IS NULL) y dice si ESTA llamada lo consumió:
     * ante dos canjes simultáneos (doble clic, el QR en dos teléfonos) solo uno gana. Con el modo de un solo
     * uso apagado, siempre se puede (el primer uso no se pisa).
     */
    public function markAsUsed(): bool
    {
        $now = now();
        $consumed = self::whereKey($this->id)->whereNull('used_at')->update(['used_at' => $now]) > 0;
        $this->refresh();

        return $consumed || ! config('portal.token_single_use', true);
    }

    /** vigente | vencido | revocado | bloqueado (la revocación manda sobre lo demás). */
    public function state(): string
    {
        return match (true) {
            $this->isRevoked() => 'revocado',
            $this->isLocked() => 'bloqueado',
            $this->isExpired() => 'vencido',
            default => 'vigente',
        };
    }

    public function attemptsLeft(): int
    {
        return max(0, self::MAX_FAILED_ATTEMPTS - (int) $this->failed_attempts);
    }

    /**
     * Suma un fallo del 2º factor en la base (atómico) y bloquea al llegar al máximo.
     * Devuelve true si con este fallo el token quedó bloqueado.
     */
    public function registerFailedAttempt(): bool
    {
        return DB::transaction(function () {
            self::whereKey($this->id)->increment('failed_attempts');
            $lockedNow = self::whereKey($this->id)
                ->whereNull('locked_at')
                ->where('failed_attempts', '>=', self::MAX_FAILED_ATTEMPTS)
                ->update(['locked_at' => now()]) > 0;
            $this->refresh();

            return $lockedNow;
        });
    }

    /** 2º factor correcto: cuenta el uso y limpia los fallos previos (el sello de uso lo pone markAsUsed). */
    public function registerSuccessfulUse(): void
    {
        self::whereKey($this->id)->update([
            'used_at' => $this->used_at ?? now(),
            'last_used_at' => now(),
            'use_count' => DB::raw('use_count + 1'),
            'failed_attempts' => 0,
        ]);
        $this->refresh();
    }

    public function revoke(?int $byUserId, ?string $reason = null): void
    {
        if ($this->isRevoked()) {
            return;
        }

        self::whereKey($this->id)->whereNull('revoked_at')->update([
            'revoked_at' => now(),
            'revoked_by_user_id' => $byUserId,
            'revoke_reason' => $reason !== null ? mb_substr($reason, 0, 255) : null,
        ]);
        $this->refresh();
    }

    public function scopeActive($query)
    {
        return $query->whereNull('revoked_at')->whereNull('locked_at')->where('expires_at', '>', now());
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Bitácora de validaciones de CURP contra RENAPO (Verificamex).
 * Append-only por diseño: es evidencia de cumplimiento (NOM-024 / LFPDPPP).
 */
class CurpValidation extends Model
{
    /** Minutos que vale una validación para aplicar los datos de RENAPO al expediente. */
    public const VIGENCIA_MINUTOS = 15;

    protected $fillable = [
        'user_id',
        'curp',
        'status',
        'response',
        'error_message',
    ];

    protected $casts = [
        'response' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * La validación válida más reciente de esa CURP hecha por esa cuenta dentro de la vigencia. Es la misma
     * regla con la que el alta de pacientes sella `curp_verified_at` (PatientsController::stampCurpIfVerified).
     */
    public static function latestValidFor(string $curp, ?int $userId): ?self
    {
        if ($userId === null) {
            return null;
        }

        return static::query()
            ->where('curp', strtoupper($curp))
            ->where('status', 'valid')
            ->where('user_id', $userId)
            ->where('created_at', '>=', now()->subMinutes(self::VIGENCIA_MINUTOS))
            ->latest('id')
            ->first();
    }
}

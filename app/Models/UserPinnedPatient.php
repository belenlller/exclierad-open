<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pin de seguimiento de un paciente por parte de un usuario clínico (M-006).
 * La propiedad la marca `user_id`:
 * la autorización de ver/editar/borrar un pin se decide por ownership (UserPinnedPatientPolicy).
 */
class UserPinnedPatient extends Model
{
    /** Niveles de seguimiento válidos (fuente de verdad server-side). */
    public const LEVELS = ['observacion', 'critico'];

    protected $fillable = [
        'user_id',
        'patient_id',
        'level',
        'reason',
        'sort_order',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /**
     * Color del nivel resuelto en el backend (clase Tailwind del tema `cr`), para que el
     * layout no reimplemente el mapeo. Tolerante a acentos/mayúsculas por datos históricos.
     */
    public function levelColor(): string
    {
        return match (strtolower($this->level ?? '')) {
            'critico', 'crítico' => 'text-rose-600',
            default => 'text-amber-600', // observacion
        };
    }

    /** Etiqueta legible del nivel. */
    public function levelLabel(): string
    {
        return match (strtolower($this->level ?? '')) {
            'critico', 'crítico' => 'Crítico',
            default => 'Observación',
        };
    }
}

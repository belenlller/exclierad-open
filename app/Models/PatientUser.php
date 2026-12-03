<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * Cuenta del paciente (guard 'patient'). Identidad estable, contraseña OPCIONAL
 * (passwordless por OTP). Ligada a uno o varios expedientes vía patient_user_links.
 */
class PatientUser extends Authenticatable
{
    use Notifiable;

    protected $fillable = ['name', 'password', 'last_login_at'];
    protected $hidden = ['password', 'remember_token'];
    protected $casts = ['password' => 'hashed', 'last_login_at' => 'datetime', 'sesiones_desde' => 'datetime'];

    public function channels(): HasMany
    {
        return $this->hasMany(PatientUserChannel::class);
    }

    public function links(): HasMany
    {
        return $this->hasMany(PatientUserLink::class);
    }

    /**
     * IDs de expedientes accesibles (vínculos con consentimiento y NO revocados). Un vínculo a un
     * expediente unificado (alias) da acceso al expediente vigente.
     */
    public function accessiblePatientIds(): array
    {
        return $this->links()
            ->whereNotNull('consent_at')
            ->whereNull('revoked_at')
            ->pluck('patient_id')
            ->map(fn ($id) => Patient::currentIdFor((int) $id))
            ->unique()
            ->values()
            ->all();
    }

    public function hasPassword(): bool
    {
        return ! empty($this->password);
    }
}

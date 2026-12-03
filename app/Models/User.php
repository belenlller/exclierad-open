<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;
    use Concerns\HasLegacyData;

    protected $fillable = [
        'name',
        'username', // acceso con usuario (el correo es opcional)
        'email',
        'password',
        'role',
        'branch_id',
        // Cuenta Dependencia: su convenio (MF-04, App\Support\AccountScope).
        'payer_id',
        // Cuenta Médico referente (rol DOCTOR): su ficha de médico que envía (MF-03).
        'doctor_id',
        'pin',
        'show_kpis',
        'dashboard_widgets',
        'active',
        // Cédula profesional y firma digitalizada del médico (se estampan en el PDF de resultados)
        'professional_id',
        'signature_path',
        // Especialidad y cédula de especialidad (firma del PDF; se imprimen solo si existen)
        'specialty',
        'specialty_professional_id',
    ];

    // `is_demo` NO es asignable en masa: solo DemoUsersSeeder lo pone (cuenta de demostración,
    // bloqueada cuando la base está en vivo — App\Support\DemoAccess).

    protected $hidden = [
        'password',
        'remember_token',
        // Marca de la sesión vigente (sesión única, App\Domain\Access\AccessPolicy): nunca sale al navegador.
        'session_token',
        // El PIN identifica a quien aprueba un descuento o una cancelación de cobro: no viaja con el usuario
        // (Catálogos y Finanzas lo mandaban dentro de cada cuenta). Quien lo muestre a propósito lo pide por nombre.
        'pin',
    ];

    protected static function booted(): void
    {
        // Matriz 2, renglón 8: fecha de la contraseña para su vencimiento, la ponga quien la ponga.
        static::saving(function (User $user) {
            if ($user->isDirty('password')) {
                $user->password_changed_at = now();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'show_kpis' => 'boolean',
            'dashboard_widgets' => 'array',
            'active' => 'boolean',
            'is_demo' => 'boolean',
            'directory_synced_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'directory_disabled_at' => 'datetime',
            // Médico referente: acceso a imágenes retirado a este médico (ReferrerImaging).
            'referrer_imaging_revoked_at' => 'datetime',
        ];
    }

    /**
     * ¿La contraseña la valida el directorio LDAP o AD? (`auth_source`, docs/LDAP.md). No es asignable
     * en masa: solo App\Domain\Ldap\DirectoryUserSync la pone al dar de alta desde el directorio.
     */
    public function isDirectoryAccount(): bool
    {
        return $this->auth_source === 'ldap';
    }

    /**
     * Notificación de restablecimiento de contraseña en español
     * (reemplaza la plantilla en inglés del framework).
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * ¿El usuario puede ver TODAS las unidades? (permiso de la matriz Roles y Plantillas:
     * scope.todas_unidades). Si no, queda casado a su unidad.
     */
    public function seesAllBranches(): bool
    {
        return \App\Support\ViewAccess::allows($this, 'scope.todas_unidades');
    }

    /**
     * Hospital Escuela: ¿ve TODOS los procedimientos o solo los que tiene asignados como radiólogo?
     * (permiso scope.todos_estudios). Maestro/residente/admin lo tienen por línea base.
     */
    public function seesAllStudies(): bool
    {
        return \App\Support\ViewAccess::allows($this, 'scope.todos_estudios');
    }

    /** ¿Es residente del Hospital Escuela? */
    public function isResident(): bool
    {
        return $this->role === \App\Enums\UserRole::RADIOLOGO_RESIDENTE;
    }

    public function residentProfile(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(ResidentProfile::class);
    }

    public function residentStat(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(ResidentStat::class);
    }

    /**
     * Unidad efectiva para filtrar datos. Fuente única del scoping por sucursal:
     *  - ve todas → respeta lo pedido en el selector (null = todas).
     *  - no ve todas → forzado a SU unidad (ignora lo pedido).
     */
    public function scopedBranch(mixed $requested = null): ?int
    {
        if (! $this->seesAllBranches()) {
            // Casado a su unidad. Si NO tiene unidad asignada y NO ve todas, queda sin alcance:
            // devuelve -1 (ninguna fila tiene branch_id -1) → no ve nada hasta asignarle unidad
            // o el permiso "Ver todas las unidades". Endurecimiento de seguridad.
            return $this->branch_id ?? -1;
        }

        return ($requested === null || $requested === '') ? null : (int) $requested;
    }

    /**
     * ¿El módulo existe para esta persona? Quien ve todas usa todos los módulos (los datos de una unidad
     * sin el módulo se protegen aparte, por ejemplo no se cobra un estudio de una sede sin caja). Los
     * demás, solo los de su unidad. Sin unidad no se apaga nada (de todos modos no ve datos: -1).
     */
    /**
     * ¿Se muestra dinero (recaudación, por cobrar, precios, pagos) para la unidad elegida? Pide el
     * permiso de cobrar y, si hay una unidad concreta, que tenga el módulo de caja: en una sede sin
     * caja (p. ej. una sucursal secundaria) el tablero y la Lista de trabajo no enseñan importes (BX-18). Con «todas», sí.
     */
    public function seesMoneyIn(?int $branchId): bool
    {
        return $this->can('cobrar') && ! Branch::lacksCaja($branchId);
    }

    public function hasBranchModule(\App\Enums\BranchModule $module): bool
    {
        if ($this->seesAllBranches() || $this->branch_id === null) {
            return true;
        }

        return $this->branch?->hasModule($module) ?? true;
    }

    /**
     * ¿Puede actuar (ver, crear, editar, borrar) sobre datos de esta unidad? Ve todas → sí; si no,
     * solo sobre la suya. Sin unidad asignada, sobre ninguna. Es la regla de las ALTAS: lo que llega
     * en el formulario se valida aquí, nunca se confía en el branch_id que manda el navegador.
     */
    public function canActInBranch(mixed $branchId): bool
    {
        if ($this->seesAllBranches()) {
            return true;
        }

        return $this->branch_id !== null && $branchId !== null && $branchId !== ''
            && (int) $this->branch_id === (int) $branchId;
    }

    public function technicianStudies(): HasMany
    {
        return $this->hasMany(Study::class, 'technician_id');
    }

    public function radiologistStudies(): HasMany
    {
        return $this->hasMany(Study::class, 'radiologist_id');
    }

    public function interpretations(): HasMany
    {
        return $this->hasMany(Interpretation::class);
    }

    public function paymentsCollected(): HasMany
    {
        return $this->hasMany(Payment::class, 'collected_by');
    }

    public function incomeEntries(): HasMany
    {
        return $this->hasMany(IncomeEntry::class);
    }

    public function expenseEntries(): HasMany
    {
        return $this->hasMany(ExpenseEntry::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    /** Pacientes que ESTE usuario ha fijado como seguimiento (M-006, por-usuario). */
    public function pinnedPatients(): HasMany
    {
        return $this->hasMany(UserPinnedPatient::class);
    }
}

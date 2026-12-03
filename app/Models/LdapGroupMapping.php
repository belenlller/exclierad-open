<?php

namespace App\Models;

use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Grupo del directorio LDAP o AD → rol y unidad del sistema (docs/LDAP.md). Solo el Administrador
 * los edita (Configuración › Directorio LDAP). El rol es uno de los que ya existen; no hay permisos
 * nuevos: la persona recibe exactamente lo que da ese rol (plantilla de Roles y Plantillas).
 */
class LdapGroupMapping extends Model
{
    protected $fillable = ['group', 'role', 'branch_id', 'priority'];

    protected function casts(): array
    {
        return [
            'role' => UserRole::class,
            'priority' => 'integer',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Roles que se pueden dar desde el directorio. Médico referente y Dependencia quedan fuera: cada
     * cuenta necesita su ficha (médico que envía o convenio) y se da de alta a mano.
     *
     * @return list<UserRole>
     */
    public static function mappableRoles(): array
    {
        return array_values(array_filter(
            UserRole::cases(),
            fn (UserRole $r) => ! in_array($r, [UserRole::DOCTOR, UserRole::DEPENDENCIA], true),
        ));
    }
}

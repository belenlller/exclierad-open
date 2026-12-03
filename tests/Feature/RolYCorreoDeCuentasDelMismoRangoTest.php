<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Rol y correo de cuentas del mismo rango o superior (revisión independiente del 29-nov-2026, H3).
 *
 * La regla del correo comparaba contra el rol ACTUAL del destino y se saltaba en dos peticiones: el
 * Administrativo A le bajaba el rol a otro Administrativo B, le cambiaba el correo (ya era de rango menor)
 * y le devolvía el rol. Ahora nadie (salvo el Administrador) cambia el rol ni el correo de una cuenta cuyo
 * rango actual es igual o mayor al suyo, ni asigna un rango igual o mayor al propio; cada cambio de rol o
 * de correo queda en la bitácora.
 */
class RolYCorreoDeCuentasDelMismoRangoTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private function editar(User $por, User $cuenta, array $extra = [])
    {
        return $this->actingAs($por)->post('/catalogs/users', array_merge([
            'id' => $cuenta->id, 'name' => $cuenta->name, 'username' => null, 'email' => $cuenta->email,
            'password' => null, 'role' => $cuenta->role->value, 'branch_id' => $cuenta->branch_id,
            'show_kpis' => false, 'active' => true,
        ], $extra));
    }

    public function test_bajar_el_rol_cambiar_el_correo_y_devolver_el_rol_no_funciona(): void
    {
        $a = $this->staff(UserRole::ADMINISTRATIVO, $this->main);
        $b = $this->staff(UserRole::ADMINISTRATIVO, $this->main);
        $correoB = $b->email;

        $this->editar($a, $b, ['role' => UserRole::RECEPCION->value])->assertForbidden();
        $this->editar($a, $b->fresh(), ['email' => 'tomada@ejemplo.test'])->assertForbidden();
        $this->editar($a, $b->fresh(), ['role' => UserRole::ADMINISTRATIVO->value])->assertSessionHasNoErrors();

        $b->refresh();
        $this->assertSame(UserRole::ADMINISTRATIVO, $b->role);
        $this->assertSame($correoB, $b->email);
    }

    public function test_nadie_asigna_un_rango_igual_o_mayor_al_propio(): void
    {
        $a = $this->staff(UserRole::ADMINISTRATIVO, $this->main);

        $this->actingAs($a)->post('/catalogs/users', [
            'name' => 'Cuenta ficticia', 'username' => 'ficticia'.uniqid(), 'password' => 'Temporal-123',
            'role' => UserRole::ADMINISTRATIVO->value, 'show_kpis' => false, 'active' => true,
        ])->assertForbidden();
        $this->assertSame(1, User::where('role', UserRole::ADMINISTRATIVO->value)->count());

        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $this->editar($a, $recepcion, ['role' => UserRole::ADMINISTRATIVO->value])->assertForbidden();
        $this->assertSame(UserRole::RECEPCION, $recepcion->fresh()->role);
    }

    public function test_cada_cambio_de_rol_o_de_correo_queda_en_la_bitacora(): void
    {
        $a = $this->staff(UserRole::ADMINISTRATIVO, $this->main);
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $admin = $this->staff(UserRole::ADMIN, null);
        $otro = $this->staff(UserRole::ADMINISTRATIVO, $this->main);

        // Rango menor: sí, y queda registrado.
        $this->editar($a, $recepcion, ['role' => UserRole::TECNICO->value, 'email' => 'recepcion.nueva@ejemplo.test'])
            ->assertSessionHasNoErrors()->assertRedirect();
        // El Administrador sí cambia rol y correo de un Administrativo.
        $this->editar($admin, $otro, ['email' => 'otro.nuevo@ejemplo.test'])->assertSessionHasNoErrors();

        $rol = AuditLog::where('action', 'USER_ROLE_CHANGED')->where('model_id', $recepcion->id)->sole();
        $this->assertSame($a->id, (int) $rol->user_id);
        $this->assertSame(UserRole::RECEPCION->value, (int) $rol->old_values['role']);
        $this->assertSame(UserRole::TECNICO->value, (int) $rol->new_values['role']);
        $this->assertTrue(AuditLog::where('action', 'USER_EMAIL_CHANGED')->where('model_id', $recepcion->id)->where('user_id', $a->id)->exists());
        $this->assertTrue(AuditLog::where('action', 'USER_EMAIL_CHANGED')->where('model_id', $otro->id)->where('user_id', $admin->id)->exists());
        $this->assertFalse(AuditLog::where('action', 'USER_ROLE_CHANGED')->where('model_id', $otro->id)->exists(), 'Sin cambio de rol, sin renglón.');
    }
}

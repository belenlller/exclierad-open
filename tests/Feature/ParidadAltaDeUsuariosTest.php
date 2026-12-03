<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Paridad por nivel, punto 5 (PA-04, seguridad): nadie da de alta ni cambia a un usuario con un rol
 * superior al propio, y ADMIN solo lo asigna otro ADMIN (el viejo nunca ofrecía Administrador en el
 * alta). Todo ficticio.
 */
class ParidadAltaDeUsuariosTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private function alta(User $by, UserRole $role, array $extra = [])
    {
        return $this->actingAs($by)->post('/catalogs/users', array_merge([
            'name' => 'Cuenta ficticia', 'username' => 'ficticia'.uniqid(), 'password' => 'Temporal-123',
            'role' => $role->value, 'show_kpis' => false, 'active' => true,
        ], $extra));
    }

    public function test_la_jerarquia_de_roles(): void
    {
        $this->assertTrue(UserRole::ADMIN->assignableBy(UserRole::ADMIN));
        $this->assertFalse(UserRole::ADMIN->assignableBy(UserRole::ADMINISTRATIVO));
        $this->assertTrue(UserRole::ADMINISTRATIVO->assignableBy(UserRole::ADMINISTRATIVO));
        $this->assertFalse(UserRole::ADMINISTRATIVO->assignableBy(UserRole::CAPTURISTA));
        $this->assertTrue(UserRole::RECEPCION->assignableBy(UserRole::CAPTURISTA));
        $this->assertFalse(UserRole::MEDICO->assignableBy(UserRole::CAPTURISTA));
        $this->assertFalse(UserRole::RECEPCION->assignableBy(null));
    }

    public function test_el_administrativo_y_el_capturista_no_dan_de_alta_un_admin(): void
    {
        foreach ([UserRole::ADMINISTRATIVO, UserRole::CAPTURISTA] as $role) {
            $this->alta($this->staff($role, $this->main), UserRole::ADMIN)->assertForbidden();
        }
        $this->assertSame(0, User::where('role', UserRole::ADMIN->value)->count());
    }

    public function test_el_capturista_no_da_de_alta_cuentas(): void
    {
        // BX-22: las cuentas son de Admin y Administrativo; el Capturista solo captura datos.
        $capturista = $this->staff(UserRole::CAPTURISTA, $this->main);

        $this->alta($capturista, UserRole::RECEPCION)->assertForbidden();
        $this->assertSame(0, User::where('role', UserRole::RECEPCION->value)->count());
    }

    public function test_nadie_se_asciende_ni_toca_una_cuenta_superior(): void
    {
        $administrativo = $this->staff(UserRole::ADMINISTRATIVO, $this->main);
        $admin = $this->staff(UserRole::ADMIN, null);

        // Ascenderse a sí mismo a ADMIN.
        $this->alta($administrativo, UserRole::ADMIN, ['id' => $administrativo->id, 'password' => null])->assertForbidden();
        $this->assertSame(UserRole::ADMINISTRATIVO, $administrativo->fresh()->role);

        // Cambiar el correo de un Admin (para restablecerle la contraseña) o su PIN.
        $this->alta($administrativo, UserRole::RECEPCION, [
            'id' => $admin->id, 'username' => null, 'email' => 'otro@test.local', 'password' => null,
        ])->assertForbidden();
        $this->actingAs($administrativo)->post("/catalogs/users/{$admin->id}/pin", ['pin' => '4321'])->assertForbidden();
        $this->assertSame(UserRole::ADMIN, $admin->fresh()->role);
    }

    public function test_el_admin_si_crea_otro_admin_y_un_rol_inexistente_no_pasa(): void
    {
        $admin = $this->staff(UserRole::ADMIN, null);

        $this->alta($admin, UserRole::ADMIN)->assertSessionHasNoErrors();
        $this->assertSame(2, User::where('role', UserRole::ADMIN->value)->count());

        $this->actingAs($admin)->post('/catalogs/users', [
            'name' => 'Rol inventado', 'username' => 'inventado', 'password' => 'Temporal-123',
            'role' => 99, 'show_kpis' => false, 'active' => true,
        ])->assertSessionHasErrors('role');
    }

    public function test_catalogos_solo_ofrece_los_roles_asignables(): void
    {
        $this->actingAs($this->staff(UserRole::ADMINISTRATIVO, $this->main))->get('/catalogs')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('roles', fn ($roles) => collect($roles)->firstWhere('value', UserRole::ADMIN->value)['assignable'] === false
                && collect($roles)->firstWhere('value', UserRole::RECEPCION->value)['assignable'] === true));
    }
}

<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Correo de una cuenta del mismo rango (revisión del 28-nov-2026).
 *
 * PA-04 ya impedía tocar una cuenta de rango SUPERIOR, pero la jerarquía admite el mismo rango: un
 * Administrativo cambiaba el correo de OTRO Administrativo y, con «¿Olvidó su contraseña?», se quedaba
 * con esa cuenta. Ahora el correo de otra cuenta solo lo cambia quien tiene un rango mayor (el
 * Administrador, cualquiera). El propio correo y el de cuentas de rango menor, sí.
 */
class CorreoDeCuentaDelMismoRangoTest extends TestCase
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

    public function test_un_administrativo_no_cambia_el_correo_de_otro_administrativo(): void
    {
        $yo = $this->staff(UserRole::ADMINISTRATIVO, $this->main);
        $otro = $this->staff(UserRole::ADMINISTRATIVO, $this->main);
        $correo = $otro->email;

        $this->editar($yo, $otro, ['email' => 'tomada@ejemplo.test'])->assertForbidden();

        $this->assertSame($correo, $otro->fresh()->email);
    }

    public function test_si_cambia_su_propio_correo_y_el_de_un_rango_menor_y_el_admin_el_de_cualquiera(): void
    {
        $yo = $this->staff(UserRole::ADMINISTRATIVO, $this->main);
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $otro = $this->staff(UserRole::ADMINISTRATIVO, $this->main);
        $admin = $this->staff(UserRole::ADMIN, null);

        $this->editar($yo, $yo, ['email' => 'mio.nuevo@ejemplo.test'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('mio.nuevo@ejemplo.test', $yo->fresh()->email);

        $this->editar($yo, $recepcion, ['email' => 'recepcion.nueva@ejemplo.test'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('recepcion.nueva@ejemplo.test', $recepcion->fresh()->email);

        $this->editar($admin, $otro, ['email' => 'otro.nuevo@ejemplo.test'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('otro.nuevo@ejemplo.test', $otro->fresh()->email);
    }

    public function test_editar_otra_cuenta_del_mismo_rango_sin_tocar_el_correo_sigue_permitido(): void
    {
        $yo = $this->staff(UserRole::ADMINISTRATIVO, $this->main);
        $otro = $this->staff(UserRole::ADMINISTRATIVO, $this->main);

        $this->editar($yo, $otro, ['name' => 'Nombre corregido'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Nombre corregido', $otro->fresh()->name);
    }
}

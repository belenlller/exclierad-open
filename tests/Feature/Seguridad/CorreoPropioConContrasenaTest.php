<?php

namespace Tests\Feature\Seguridad;

use App\Enums\UserRole;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Revisión de seguridad del 23-nov, hallazgo 3: «Mi cuenta» cambiaba el correo sin la contraseña actual. Con una
 * sesión ajena abierta (equipo compartido de recepción) bastaba poner un correo propio y pedir «olvidé mi
 * contraseña» para quedarse con la cuenta. Ahora el correo se cambia como la contraseña: con la actual. Las
 * cuentas del directorio no lo cambian aquí (el directorio lo vuelve a escribir en cada acceso). En el demo
 * público el candado de configuración sigue dando 403 antes. Datos ficticios.
 */
class CorreoPropioConContrasenaTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::flushCache();
    }

    private function cuenta(): User
    {
        // BuildsBranchFixtures::staff le pone la contraseña «secret».
        return $this->staff(UserRole::RECEPCION, $this->main);
    }

    public function test_sin_la_contrasena_actual_no_cambia_el_correo(): void
    {
        $user = $this->cuenta();
        $original = $user->email;

        $this->actingAs($user)->from('/configuracion')
            ->put('/configuracion/perfil', ['email' => 'correo-ajeno@ejemplo.test'])
            ->assertRedirect('/configuracion')
            ->assertSessionHasErrors(['current_password' => 'Escribe tu contraseña actual para cambiar el correo.']);
        $this->assertSame($original, $user->fresh()->email);
    }

    public function test_con_una_contrasena_equivocada_tampoco(): void
    {
        $user = $this->cuenta();
        $original = $user->email;

        $this->actingAs($user)->from('/configuracion')
            ->put('/configuracion/perfil', ['email' => 'correo-ajeno@ejemplo.test', 'current_password' => 'no-es-la-clave'])
            ->assertSessionHasErrors(['current_password' => 'La contraseña actual no es correcta.']);
        $this->assertSame($original, $user->fresh()->email);
    }

    public function test_con_la_contrasena_actual_si_cambia(): void
    {
        $user = $this->cuenta();

        $this->actingAs($user)->from('/configuracion')
            ->put('/configuracion/perfil', ['email' => 'nuevo-correo@ejemplo.test', 'current_password' => 'secret'])
            ->assertRedirect('/configuracion')
            ->assertSessionHasNoErrors();
        $this->assertSame('nuevo-correo@ejemplo.test', $user->fresh()->email);
    }

    public function test_una_cuenta_del_directorio_no_cambia_su_correo_aqui(): void
    {
        $user = $this->cuenta();
        $user->forceFill(['auth_source' => 'ldap'])->save();
        $original = $user->email;

        $this->actingAs($user)->from('/configuracion')
            ->put('/configuracion/perfil', ['email' => 'correo-ajeno@ejemplo.test', 'current_password' => 'secret'])
            ->assertSessionHasErrors(['email' => 'Tu correo es el del directorio de la institución y se cambia allá.']);
        $this->assertSame($original, $user->fresh()->email);
    }
}

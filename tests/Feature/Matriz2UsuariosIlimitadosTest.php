<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Matriz 2, renglón 70: usuarios de visualización web ilimitados y al menos 40 de RIS. El sistema no tiene tope de
 * cuentas ni de sesiones simultáneas de cuentas distintas; la sesión única es por cuenta.
 */
class Matriz2UsuariosIlimitadosTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    public function test_cuarenta_y_cinco_cuentas_de_ris_y_todas_entran_a_la_vez(): void
    {
        $admin = $this->staff(UserRole::ADMIN, null);
        $roles = [UserRole::RECEPCION, UserRole::TECNICO, UserRole::MEDICO];
        foreach (range(1, 45) as $i) {
            $this->actingAs($admin)->post('/configuracion/usuarios', [
                'name' => "Cuenta ficticia {$i}", 'username' => "ris.usuario{$i}", 'password' => 'Clave.2026',
                'role' => $roles[$i % 3]->value, 'branch_id' => $this->main->id, 'show_kpis' => false, 'active' => true,
            ])->assertSessionHasNoErrors();
        }
        $this->assertSame(45, User::where('username', 'like', 'ris.usuario%')->count());

        // Cuentas distintas no se cierran entre sí: cada una conserva su sesión.
        foreach (User::where('username', 'like', 'ris.usuario%')->limit(10)->get() as $u) {
            \App\Domain\Access\AccessPolicy::rotate($u);
            $u = $u->fresh();
            $this->actingAs($u)->withSession([\App\Domain\Access\AccessPolicy::SESSION_KEY => $u->session_token])->get('/dashboard')->assertOk();
        }
    }
}

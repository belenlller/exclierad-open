<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\UserViewOverride;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Matriz 2, renglón 67: permisos por grupo (plantilla del rol) e individuales, con la capacidad de copiar los
 * permisos de un usuario a otro o a varios. Solo el Administrador y con bitácora.
 */
class Matriz2PermisosTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    public function test_copiar_permisos_a_uno_y_a_un_grupo_con_bitacora(): void
    {
        $admin = $this->staff(UserRole::ADMIN, null);
        $source = $this->staff(UserRole::RECEPCION, $this->main);
        $a = $this->staff(UserRole::TECNICO, $this->main);
        $b = $this->staff(UserRole::TECNICO, $this->main);
        UserViewOverride::create(['user_id' => $source->id, 'view_key' => 'menu.agenda', 'capability' => 'ver', 'enabled' => false]);
        UserViewOverride::create(['user_id' => $source->id, 'view_key' => 'menu.worklist', 'capability' => 'crear', 'enabled' => true]);
        UserViewOverride::create(['user_id' => $a->id, 'view_key' => 'menu.pacientes', 'capability' => 'ver', 'enabled' => false]);

        $this->actingAs($admin)->post('/configuracion/permisos/copiar', [
            'source_user_id' => $source->id, 'target_user_ids' => [$a->id, $b->id], 'copy_role' => true,
        ])->assertSessionHasNoErrors();

        foreach ([$a, $b] as $u) {
            $this->assertEqualsCanonicalizing(['menu.agenda|ver|0', 'menu.worklist|crear|1'],
                UserViewOverride::where('user_id', $u->id)->get()->map(fn ($o) => "{$o->view_key}|{$o->capability}|".(int) $o->enabled)->all());
            $this->assertSame(UserRole::RECEPCION, $u->fresh()->role);
        }
        $log = AuditLog::where('action', 'USER_PERMISSIONS_COPIED')->where('model_id', $a->id)->first();
        $this->assertNotNull($log);
        $this->assertSame(['menu.pacientes|ver=off'], $log->old_values['overrides']);
        $this->assertSame(UserRole::TECNICO->value, $log->old_values['role']);
    }

    public function test_solo_el_administrador_y_nunca_se_copia_el_rol_de_administrador(): void
    {
        $admin = $this->staff(UserRole::ADMIN, null);
        $otherAdmin = $this->staff(UserRole::ADMIN, null);
        $target = $this->staff(UserRole::RECEPCION, $this->main);
        $payload = ['source_user_id' => $otherAdmin->id, 'target_user_ids' => [$target->id], 'copy_role' => true];

        foreach ([UserRole::ADMINISTRATIVO, UserRole::MEDICO, UserRole::RECEPCION] as $role) {
            $this->actingAs($this->staff($role, $this->main))->post('/configuracion/permisos/copiar', $payload)->assertForbidden();
        }
        $this->actingAs($admin)->post('/configuracion/permisos/copiar', $payload)->assertStatus(422);
        $this->assertSame(UserRole::RECEPCION, $target->fresh()->role);
        // A sí mismo, no.
        $this->actingAs($admin)->post('/configuracion/permisos/copiar', ['source_user_id' => $target->id, 'target_user_ids' => [$target->id]])
            ->assertSessionHasErrors('target_user_ids.0');
    }

    public function test_cambiar_permisos_individuales_y_del_grupo_deja_bitacora(): void
    {
        $admin = $this->staff(UserRole::ADMIN, null);
        $u = $this->staff(UserRole::TECNICO, $this->main);
        $this->actingAs($admin)->put("/configuracion/usuarios/{$u->id}/permisos", ['overrides' => ['menu.agenda|ver' => 'off']])->assertRedirect();
        $this->assertTrue(AuditLog::where('action', 'USER_PERMISSIONS_UPDATED')->where('model_id', $u->id)->exists());
        $route = collect(\Illuminate\Support\Facades\Route::getRoutes())->first(fn ($r) => str_contains($r->getActionName(), 'saveRolePermissions'));
        $this->actingAs($admin)->call($route->methods()[0], '/'.$route->uri(), ['role' => UserRole::TECNICO->value, 'settings' => ['menu.agenda|ver' => 'off']])->assertRedirect();
        $this->assertTrue(AuditLog::where('action', 'ROLE_PERMISSIONS_UPDATED')->exists());
    }
}

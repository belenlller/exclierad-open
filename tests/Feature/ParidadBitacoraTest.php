<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Paridad por nivel, punto 9 (PA-09): bitácora de solo lectura sobre audit_log para el Administrador,
 * con filtros por fechas, módulo y usuario y paginada (el viejo tenía `/records`). Todo ficticio.
 */
class ParidadBitacoraTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private function log(?int $userId, string $action, string $when): AuditLog
    {
        $log = AuditLog::create(['user_id' => $userId, 'action' => $action, 'description' => "Prueba {$action}"]);
        $log->forceFill(['created_at' => $when])->save();

        return $log;
    }

    public function test_solo_el_admin_entra(): void
    {
        foreach ([UserRole::ADMINISTRATIVO, UserRole::RECEPCION, UserRole::MEDICO, UserRole::CAPTURISTA] as $role) {
            $this->actingAs($this->staff($role, $this->main))->get(route('audit.index'))->assertForbidden();
        }
        $this->actingAs($this->staff(UserRole::ADMIN, null))->get(route('audit.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('AuditLog')->has('modules')->has('users'));
    }

    public function test_filtra_por_fechas_modulo_y_usuario(): void
    {
        $admin = $this->staff(UserRole::ADMIN, null);
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $this->log($recepcion->id, 'STUDY_SCHEDULE', now()->subDay()->toDateTimeString());
        $this->log($recepcion->id, 'POS_CHECKOUT', now()->subDay()->toDateTimeString());
        $this->log($admin->id, 'LOGIN_SUCCESS', now()->subDay()->toDateTimeString());
        $this->log($recepcion->id, 'POS_CHECKOUT', now()->subDays(30)->toDateTimeString());

        $get = fn (array $q) => $this->actingAs($admin)->get(route('audit.index', $q))->assertOk();

        $get([])->assertInertia(fn (Assert $p) => $p->where('pagination.total', 3));
        $get(['modulo' => 'caja'])->assertInertia(fn (Assert $p) => $p->where('pagination.total', 1)->where('rows.0.action', 'POS_CHECKOUT')->where('rows.0.module', 'Caja y facturación'));
        $get(['modulo' => 'agenda'])->assertInertia(fn (Assert $p) => $p->where('pagination.total', 1)->where('rows.0.action', 'STUDY_SCHEDULE'));
        $get(['modulo' => 'estudios'])->assertInertia(fn (Assert $p) => $p->where('pagination.total', 0));
        $get(['usuario' => $admin->id])->assertInertia(fn (Assert $p) => $p->where('pagination.total', 1)->where('rows.0.action', 'LOGIN_SUCCESS'));
        $get(['desde' => now()->subDays(40)->toDateString(), 'modulo' => 'caja'])->assertInertia(fn (Assert $p) => $p->where('pagination.total', 2));
    }

    public function test_pagina_de_50_en_50_y_no_hay_rutas_de_escritura(): void
    {
        $admin = $this->staff(UserRole::ADMIN, null);
        for ($i = 0; $i < 55; $i++) {
            $this->log($admin->id, 'LOGIN_SUCCESS', now()->toDateTimeString());
        }
        $this->actingAs($admin)->get(route('audit.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('rows', 50)->where('pagination.last', 2));
        $this->actingAs($admin)->get(route('audit.index', ['page' => 2]))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('rows', 5));

        $this->actingAs($admin)->delete('/bitacora')->assertStatus(405);
        $this->actingAs($admin)->get(route('audit.index', ['modulo' => 'inventado']))->assertSessionHasErrors('modulo');
    }
}

<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Setting;
use App\Support\ViewAccess;
use Database\Seeders\FeatureFlagsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Paridad por nivel, punto 10 (PA-15, pregunta 8): se apaga por omisión lo que sobra en el menú.
 * Hospital Escuela solo para docentes y Admin; Ligado PACS solo para el Admin; Biopsias apagado en la
 * instancia de hemodiálisis (la instancia de hemodiálisis). Todo ficticio.
 */
class ParidadMenusPorOmisionTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    public function test_hospital_escuela_solo_para_docentes_y_admin(): void
    {
        foreach ([UserRole::MEDICO, UserRole::TECNICO, UserRole::CAPTURISTA, UserRole::DEPENDENCIA, UserRole::ADMINISTRATIVO] as $role) {
            $u = $this->staff($role, $this->main);
            $this->assertFalse(ViewAccess::allows($u, 'menu.docencia'), "{$role->name} no ve Hospital Escuela");
            $this->actingAs($u)->get(route('docencia.index'))->assertForbidden();
        }
        foreach ([UserRole::ADMIN, UserRole::RADIOLOGO_MAESTRO, UserRole::RADIOLOGO_RESIDENTE] as $role) {
            $this->assertTrue(Gate::forUser($this->staff($role, null))->allows('ver-docencia'), "{$role->name} sí");
        }
    }

    public function test_ligado_pacs_apagado_por_omision_salvo_para_el_admin(): void
    {
        foreach ([UserRole::ADMINISTRATIVO, UserRole::RECEPCION, UserRole::TECNICO, UserRole::MEDICO, UserRole::RADIOLOGO_MAESTRO] as $role) {
            $u = $this->staff($role, $this->main);
            $this->assertFalse(ViewAccess::allows($u, 'menu.pacs'), "{$role->name} no ve Ligado PACS");
            // 403 por la vista apagada (o 404 si la sede de prueba no tiene el módulo PACS): nunca entra.
            $this->assertContains($this->actingAs($u)->get('/imagenes/revision')->status(), [403, 404]);
        }
        $this->assertTrue(ViewAccess::allows($this->staff(UserRole::ADMIN, null), 'menu.pacs'));

        // Configuración lo enciende por rol a quien puede ligar, pero nunca a quien no tiene el permiso.
        \App\Models\RoleViewSetting::create(['role' => UserRole::RECEPCION->value, 'view_key' => 'menu.pacs', 'capability' => 'ver', 'enabled' => true]);
        \App\Models\RoleViewSetting::create(['role' => UserRole::CAPTURISTA->value, 'view_key' => 'menu.pacs', 'capability' => 'ver', 'enabled' => true]);
        $this->assertTrue(ViewAccess::allows($this->staff(UserRole::RECEPCION, $this->main), 'menu.pacs'));
        $this->assertFalse(ViewAccess::allows($this->staff(UserRole::CAPTURISTA, $this->main), 'menu.pacs'));
    }

    public function test_biopsias_apagado_por_omision_en_la_instancia_de_hemodialisis(): void
    {
        config(['features.hemodialisis' => true]);
        Setting::query()->where('key', 'biopsias_enabled')->delete();
        (new FeatureFlagsSeeder)->run();
        $this->assertFalse((bool) Setting::get('biopsias_enabled', true));

        // La migración de datos apaga la bandera ya sembrada en la instancia de hemodiálisis.
        Setting::set('biopsias_enabled', true);
        (require database_path('migrations/2026_10_26_120000_turn_off_biopsias_in_hemodialysis_instance.php'))->up();
        $this->assertFalse((bool) Setting::get('biopsias_enabled', true));
    }

    public function test_en_la_instancia_principal_biopsias_sigue_encendido(): void
    {
        config(['features.hemodialisis' => false]);
        Setting::query()->where('key', 'biopsias_enabled')->delete();
        (new FeatureFlagsSeeder)->run();
        (require database_path('migrations/2026_10_26_120000_turn_off_biopsias_in_hemodialysis_instance.php'))->up();
        $this->assertTrue((bool) Setting::get('biopsias_enabled', true));
    }
}

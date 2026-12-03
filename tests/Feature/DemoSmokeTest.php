<?php

namespace Tests\Feature;

use App\Support\DemoAccess;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Recorrido mínimo del DEMO sembrado desde cero (`migrate --seed`): cada perfil del acceso rápido
 * entra y su tablero abre; las pantallas principales del RIS-PACS responden; los módulos
 * quirúrgicos/hospitalarios no se ven (apagados por defecto, código conservado).
 */
class DemoSmokeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_cada_perfil_entra_y_ve_su_tablero(): void
    {
        foreach (array_keys(DemoAccess::PROFILES) as $profile) {
            $this->post('/demo-login', ['profile' => $profile])->assertRedirect('/dashboard');
            $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Dashboard'));
            $this->post('/logout');
        }
    }

    public function test_direccion_recorre_las_pantallas_principales(): void
    {
        $this->post('/demo-login', ['profile' => 'direccion']);

        foreach (['/main', '/agenda', '/interpretations', '/patients', '/catalogs', '/dicom', '/finances',
            '/corte', '/facturas', '/emisores', '/reports', '/inventory', '/docencia', '/configuracion'] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_los_modulos_quirurgicos_no_se_ven_en_el_demo(): void
    {
        $this->post('/demo-login', ['profile' => 'direccion']);

        $this->get('/agenda-qx')->assertNotFound();

        $this->get('/configuracion')->assertInertia(fn (Assert $page) => $page
            ->where('system.surgical_visible', false)
            ->where('auth.views', fn ($views) => ! ($views['menu.agenda_qx'] ?? false)
                && ! ($views['proc.anestesia'] ?? false)
                && ! ($views['proc.notasqx'] ?? false)
                && ! ($views['proc.enfermeria'] ?? false)
                && ! ($views['proc.kardex'] ?? false)));

        $this->get('/inventory')->assertInertia(fn (Assert $page) => $page->where('hospitalModules', false));
    }
}

<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Middleware\CapturistaSoloCaptura;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\RoleViewSetting;
use App\Support\DashboardWidgets;
use App\Support\ViewAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * BX-22 (decisión de producto, 2026-10-24): el Capturista solo captura. Ve y da de alta en los módulos operativos;
 * no modifica ni borra nada, y no entra a configuración, usuarios, dinero ni dirección. Todo ficticio.
 */
class CapturistaSoloCapturaTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private function capturista()
    {
        return $this->staff(UserRole::CAPTURISTA, $this->main);
    }

    public function test_no_tiene_configuracion_dinero_ni_direccion(): void
    {
        $cap = $this->capturista();

        foreach (['ver-reportes', 'ver-finanzas', 'gestionar-dicom', 'gestionar-facturacion', 'gestionar-marketing',
            'gestionar-legales', 'ver-creditos', 'gestionar-usuarios', 'cobrar', 'ver-corte', 'facturar',
            'entregar-resultados', 'editar', 'eliminar', 'registrar-envio-patologia',
            'ver-interpretaciones', 'consultar-interpretaciones', 'ver-biopsias'] as $gate) {
            $this->assertFalse(Gate::forUser($cap)->allows($gate), "El capturista no debe tener {$gate}");
        }
        foreach (['gestionar-catalogos', 'ver-pacientes', 'operar-agenda', 'operar-worklist', 'gestionar-inventario'] as $gate) {
            $this->assertTrue(Gate::forUser($cap)->allows($gate), "El capturista debe tener {$gate}");
        }

        foreach (['/reports', '/finances', '/emisores', '/marketing', '/documentoslegales', '/ai-credits', '/dicom', '/corte'] as $url) {
            $status = $this->actingAs($cap)->get($url)->getStatusCode();
            $this->assertContains($status, [403, 404], "{$url} respondió {$status}");
        }
    }

    public function test_da_de_alta_pero_no_modifica(): void
    {
        $cap = $this->capturista();
        $datos = [
            'first_name' => 'Ficticio', 'paternal_last_name' => 'Captura', 'gender' => 'M', 'birth_date' => '1990-05-05',
            'state' => 'Chihuahua', 'municipality' => 'Chihuahua', 'phone_primary' => '6140000000',
            'duplicate_confirmed' => true,
        ];

        // Alta de paciente y de convenio: sí.
        $this->actingAs($cap)->post('/patients', $datos)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(1, Patient::where('first_name', 'Ficticio')->count());
        $this->actingAs($cap)->post('/catalogs/payers', ['name' => 'Convenio capturado', 'active' => true])
            ->assertSessionHasNoErrors();
        $this->assertTrue(Payer::where('name', 'Convenio capturado')->exists());

        // La misma alta con `id` es una modificación: no.
        $existente = $this->patient();
        $this->actingAs($cap)->post('/patients', [...$datos, 'id' => $existente->id, 'first_name' => 'Cambiado'])
            ->assertForbidden();
        $this->assertSame('Paciente', $existente->fresh()->first_name);
        $this->actingAs($cap)->post('/catalogs/payers', ['id' => $this->payer->id, 'name' => 'Renombrado', 'active' => false])
            ->assertForbidden();
        $this->assertSame('Convenio de prueba', $this->payer->fresh()->name);

        // Guardar, cancelar o entregar un estudio, y mover o borrar citas: no.
        $study = $this->studyIn($this->main);
        $this->actingAs($cap)->put("/studies/{$study->id}", ['study_id' => $study->id])->assertForbidden();
        $this->actingAs($cap)->post("/studies/{$study->id}/cancel", ['cancel_reason' => 'x'])->assertForbidden();
        $this->actingAs($cap)->post("/studies/{$study->id}/deliver", [])->assertForbidden();
        $this->actingAs($cap)->delete("/agenda/appointments/{$study->id}")->assertForbidden();
    }

    public function test_conserva_lo_de_su_sesion(): void
    {
        $cap = $this->capturista();

        // Con la contraseña actual, como cualquier cuenta (revisión de seguridad del 23-nov, hallazgo 3).
        $this->actingAs($cap)->put('/configuracion/perfil', ['email' => 'captura-nueva@test.local', 'current_password' => 'secret'])->assertRedirect();
        $this->assertSame('captura-nueva@test.local', $cap->fresh()->email);
        $this->actingAs($cap)->post('/logout')->assertRedirect();
    }

    public function test_toda_escritura_no_listada_se_niega(): void
    {
        // La lista blanca solo nombra rutas que existen (un nombre mal escrito dejaría un hueco silencioso
        // en la otra dirección: una alta legítima negada).
        foreach (CapturistaSoloCaptura::PERMITIDAS as $name) {
            $this->assertTrue(Route::has($name), "La ruta {$name} no existe");
        }

        $cap = $this->capturista();
        $this->actingAs($cap)->put('/configuracion/sistema', [])->assertForbidden();
        $this->actingAs($cap)->post('/configuracion/usuarios', [])->assertForbidden();
        $this->actingAs($cap)->post('/inventory/transfer', [])->assertForbidden();
    }

    public function test_ninguna_plantilla_le_abre_editar_o_eliminar(): void
    {
        foreach (['editar', 'eliminar'] as $capability) {
            RoleViewSetting::create(['role' => UserRole::CAPTURISTA->value, 'view_key' => 'menu.catalogos',
                'capability' => $capability, 'enabled' => true]);
        }
        $caps = ViewAccess::capabilities($this->capturista())['menu.catalogos'];

        $this->assertTrue($caps['ver']);
        $this->assertTrue($caps['crear']);
        $this->assertFalse($caps['editar'] ?? false);
        $this->assertFalse($caps['eliminar'] ?? false);
    }

    public function test_su_tablero_arranca_con_widgets_y_sin_dinero(): void
    {
        $cap = $this->capturista();
        $defaults = DashboardWidgets::defaultForRole(UserRole::CAPTURISTA->value);
        $this->assertNotEmpty($defaults);

        $permitidos = collect(DashboardWidgets::allowedFor($cap))->pluck('key')->all();
        foreach (['recaudacion_hoy', 'por_cobrar', 'lista_por_cobrar', 'ingresos_dia', 'recaudacion_unidad', 'descuentos_periodo'] as $dinero) {
            $this->assertNotContains($dinero, $permitidos);
            $this->assertNotContains($dinero, $defaults);
        }
        foreach ($defaults as $key) {
            $this->assertContains($key, $permitidos);
        }

        $this->actingAs($cap)->get('/dashboard')->assertOk();
    }

    public function test_bx26_sin_procedimientos_ni_biopsias_con_catalogos_e_inventarios(): void
    {
        $cap = $this->capturista();

        // Menú: conserva Catálogos e Inventarios; Procedimientos y Biopsias desaparecen, aunque una
        // plantilla de rol intente encenderlos.
        foreach (['menu.interpretaciones', 'menu.biopsias'] as $key) {
            RoleViewSetting::create(['role' => UserRole::CAPTURISTA->value, 'view_key' => $key,
                'capability' => 'ver', 'enabled' => true]);
        }
        $ver = ViewAccess::for($cap);
        $this->assertFalse($ver['menu.interpretaciones']);
        $this->assertFalse($ver['menu.biopsias']);
        $this->assertTrue($ver['menu.catalogos']);
        $this->assertTrue($ver['menu.inventarios']);

        // Rutas, incluidas las de solo consulta: 403.
        $study = $this->studyIn($this->main);
        foreach (['/interpretations', '/procedimientos', '/main/estudios', '/interpretations/patients/search?q=x',
            "/studies/{$study->id}/interpretations/pdf", "/studies/{$study->id}/dicom",
            '/biopsias', '/biopsias/tablero', "/biopsias/{$study->id}"] as $url) {
            $this->actingAs($cap)->get($url)->assertForbidden();
        }
        $this->actingAs($cap)->post("/studies/{$study->id}/open")->assertForbidden();

        // Catálogos e Inventarios siguen abiertos.
        $this->actingAs($cap)->get('/catalogs')->assertOk();
        $this->actingAs($cap)->get('/inventory')->assertOk();
    }
}

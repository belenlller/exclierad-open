<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\User;
use App\Support\DashboardWidgets;
use App\Support\Terms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * BM-06: terminología por instancia (config/terminologia.php). En un centro de imagen nada cambia; con el
 * módulo de hemodiálisis encendido, los textos de radiología se sustituyen por los de la unidad.
 */
class InstanceTermsTest extends TestCase
{
    use RefreshDatabase;

    public function test_en_un_centro_de_imagen_todo_queda_igual(): void
    {
        config(['features.hemodialisis' => false, 'terminologia.perfil' => '']);

        $this->assertSame('radiologia', Terms::profile());
        $this->assertSame([], Terms::overrides());
        $this->assertSame('Aprobado', StudyStatus::APROBADO->label());
        $this->assertSame('En revisión', StudyStatus::EN_REVISION->label());
        $this->assertSame('Para entrega', StudyStatus::PARA_ENTREGA->label());
        $byKey = DashboardWidgets::byKey();
        $this->assertSame('Estudios hoy', $byKey['estudios_hoy']['label']);
        $this->assertArrayHasKey('para_entrega', $byKey);
        $this->assertArrayHasKey('pendientes_interpretar', $byKey);

        $this->actingAs($this->admin())->get('/patients')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('terms', []));
    }

    public function test_con_hemodialisis_los_textos_son_de_la_unidad(): void
    {
        config(['features.hemodialisis' => true, 'terminologia.perfil' => '']);

        $this->assertSame('hemodialisis', Terms::profile());
        $this->assertSame('Nota cerrada', StudyStatus::APROBADO->label());
        $this->assertSame('Nota en revisión', StudyStatus::EN_REVISION->label());
        $this->assertSame('Agendado', StudyStatus::AGENDADO->label(), 'Lo que no cambia se queda igual.');
        $byKey = DashboardWidgets::byKey();
        $this->assertSame('Sesiones hoy', $byKey['estudios_hoy']['label']);
        foreach (['para_entrega', 'retrasos', 'pendientes_interpretar', 'lista_para_entrega'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $byKey);
        }
        $this->assertNotContains('para_entrega', DashboardWidgets::defaultForRole(UserRole::RECEPCION->value));

        $this->actingAs($this->admin())->get('/patients')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('terms', fn ($terms) => collect($terms)->get('auth.titular') === 'La plataforma clínica para tu unidad de hemodiálisis.'
                    && collect($terms)->get('patients.col_estudios') === 'Sesiones'));
    }

    public function test_el_perfil_se_puede_forzar_por_instancia(): void
    {
        config(['features.hemodialisis' => true, 'terminologia.perfil' => 'radiologia']);

        $this->assertSame('Aprobado', StudyStatus::APROBADO->label());
        $this->assertSame([], Terms::overrides());
    }

    public function test_las_pantallas_usan_la_terminologia_sin_nombres_de_empresa(): void
    {
        foreach (['Pages/Worklist.vue', 'Pages/Patients.vue'] as $file) {
            $src = (string) file_get_contents(resource_path("js/{$file}"));
            $this->assertMatchesRegularExpression("/\\b(t|term)\\('(worklist|patients)\\./", $src, $file);
            $this->assertStringNotContainsStringIgnoringCase('centro renal demo', $src, $file);
        }
        // El login toma su texto de la marca (BRAND_LOGIN_*, con omisión por giro), no de la terminología.
        $login = (string) file_get_contents(resource_path('js/Components/AuthBrandPanel.vue'));
        $this->assertStringContainsString('brand.login_headline', $login);
        $this->assertStringNotContainsStringIgnoringCase('centro renal demo', $login);
    }

    /** BM-06 (resto): roles, notas quirúrgicas y módulos de radiología; la instancia principal queda igual. */
    public function test_bm06_roles_notas_y_menu_de_hemodialisis(): void
    {
        config(['features.hemodialisis' => false, 'terminologia.perfil' => '']);
        $admin = $this->admin();
        $this->assertSame('Médico Radiólogo', UserRole::MEDICO->label());
        $this->assertSame('Técnico', UserRole::TECNICO->label());
        $this->assertSame([], Terms::hiddenViews());
        $this->assertTrue(\App\Support\ViewAccess::for($admin)['menu.marketing']);
        $patient = \App\Models\Patient::create(['first_name' => 'Ficticio', 'paternal_last_name' => 'Prueba', 'birth_date' => '1970-01-01',
            'municipality' => 'NO ESPECIFICADO', 'phone_primary' => '5500000000']);
        $this->actingAs($admin)->get("/patients/{$patient->id}/expediente")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('newNoteTypes.pre_operatoria'));

        config(['features.hemodialisis' => true]);
        $this->assertSame('Médico', UserRole::MEDICO->label());
        $this->assertSame('Enfermería', UserRole::TECNICO->label());
        $this->assertSame('Administrador', UserRole::ADMIN->label());
        $this->assertSame('Nota entregada', StudyStatus::ENTREGADO->label());
        $views = \App\Support\ViewAccess::for($admin->fresh());
        foreach (['menu.docencia', 'menu.dicom', 'menu.pacs', 'menu.marketing', 'menu.creditos'] as $key) {
            $this->assertFalse($views[$key], "{$key} no existe en hemodiálisis, ni para el Administrador");
        }
        $this->assertTrue($views['menu.worklist']);
        $this->actingAs($admin)->get("/patients/{$patient->id}/expediente")->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('noteTypes.pre_operatoria')
                ->missing('newNoteTypes.pre_operatoria')
                ->missing('newNoteTypes.procedimiento_biopsia')
                ->has('newNoteTypes.evolucion')
                ->where('auth.user.role_label', 'Administrador'));

        foreach (['Pages/Expediente.vue', 'Pages/Catalogs.vue', 'Pages/Corte.vue'] as $file) {
            $src = (string) file_get_contents(resource_path("js/{$file}"));
            $this->assertMatchesRegularExpression("/\\b(t|term)\\('(expediente|catalogo|corte)\\./", $src, $file);
        }
    }

    /** BX: reportes y Configuración sin terminología de radiología en hemodiálisis; la instancia principal queda igual. */
    public function test_bx_reportes_y_configuracion_de_hemodialisis(): void
    {
        $settingsKeys = fn (Assert $page) => collect($page->toArray()['props']['viewGroups'])->pluck('views')->flatten(1)->pluck('key');

        config(['features.hemodialisis' => false, 'terminologia.perfil' => '']);
        $admin = $this->admin();
        $this->assertSame([], Terms::hiddenReports());
        $this->actingAs($admin)->get('/reports?tipo=modalidad')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('tipo', 'modalidad')->where('hiddenReports', []));
        $this->actingAs($admin)->get('/reports?tipo=residentes')->assertInertia(fn (Assert $page) => $page->where('tipo', 'residentes'));
        $csv = $this->actingAs($admin)->get('/reports/export?tipo=productividad')->streamedContent();
        $this->assertStringContainsString('Radiólogo', $csv);
        $this->actingAs($admin)->get('/configuracion')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('system.worklist_applies', true)
                ->where('viewGroups', fn ($g) => $settingsKeys($page)->contains('menu.dicom') && $settingsKeys($page)->contains('menu.pacs')));

        config(['features.hemodialisis' => true]);
        $this->assertSame(['modalidad', 'residentes'], Terms::hiddenReports());
        foreach (['modalidad', 'residentes'] as $tipo) {
            $this->actingAs($admin)->get("/reports?tipo={$tipo}")->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('tipo', 'directivo')->where('hiddenReports', ['modalidad', 'residentes']));
        }
        $this->actingAs($admin)->get('/reports')->assertInertia(fn (Assert $page) => $page
            ->where('terms', fn ($t) => collect($t)->get('reportes.por_tipo') === 'Sesiones por servicio'
                && collect($t)->get('reportes.productividad_desc') === 'Sesiones por enfermería y médico'));
        $csv = $this->actingAs($admin)->get('/reports/export?tipo=productividad')->streamedContent();
        $this->assertStringContainsString('Enfermería', $csv);
        $this->assertStringNotContainsString('Radiólogo', $csv);
        $this->assertStringNotContainsString('Estudios', $this->actingAs($admin)->get('/reports/export?tipo=directivo')->streamedContent());

        // Configuración: sin filas DICOM / Worklist ni Ligado PACS, y DICOM apagado aunque el ajuste diga «sí».
        \App\Models\Setting::set('worklist_enabled', true);
        $this->actingAs($admin)->get('/configuracion')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('system.worklist_applies', false)
                ->where('viewGroups', fn ($g) => ! $settingsKeys($page)->contains('menu.dicom') && ! $settingsKeys($page)->contains('menu.pacs')
                    && $settingsKeys($page)->contains('menu.worklist')));
        $this->actingAs($admin)->put('/configuracion/sistema', ['worklist_enabled' => false, 'quirofano_enabled' => false,
            'expediente_qx_enabled' => false, 'inventario_avanzado_enabled' => false, 'residente_ia_enabled' => false]);
        $this->assertTrue((bool) \App\Models\Setting::get('worklist_enabled'), 'El ajuste de DICOM no se toca desde un centro sin imagen.');

        $reports = (string) file_get_contents(resource_path('js/Pages/Reports.vue'));
        $this->assertStringContainsString("term('reportes.por_tipo', 'Estudios por tipo de estudio')", $reports);
        $this->assertStringContainsString('!props.hiddenReports.includes(t.value)', $reports);
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin.terms@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN->value, 'branch_id' => Branch::create(['name' => 'Matriz'])->id,
        ]);
    }
}

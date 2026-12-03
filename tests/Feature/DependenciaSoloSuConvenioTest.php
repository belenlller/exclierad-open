<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Interpretation;
use App\Models\Payer;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * MF-04: la cuenta Dependencia solo ve los estudios de SU convenio (users.payer_id), en la bandeja,
 * la búsqueda de pacientes, el PDF y el tablero; el resto de la zona autenticada le da 403
 * (CuentaExternaSoloConsulta). Todo ficticio.
 */
class DependenciaSoloSuConvenioTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private Payer $publico;

    protected function setUp(): void
    {
        parent::setUp();
        $this->publico = Payer::create(['name' => 'Público en general de prueba', 'active' => true]);
    }

    private function dependencia(?Payer $payer): User
    {
        $user = $this->staff(UserRole::DEPENDENCIA, $this->main);
        $user->forceFill(['payer_id' => $payer?->id])->save();

        return $user;
    }

    private function approvedStudy(Payer $payer, string $apellido): Study
    {
        $study = $this->studyIn($this->main, StudyStatus::APROBADO);
        $study->update(['payer_id' => $payer->id]);
        $study->patient->update(['paternal_last_name' => $apellido]);
        Interpretation::create(['study_id' => $study->id, 'study_type_id' => $this->studyType->id, 'text' => 'Reporte ficticio',
            'kind' => 'oficial', 'is_current' => true, 'version' => 1, 'status' => StudyStatus::APROBADO->value, 'approved_at' => now()]);

        return $study;
    }

    public function test_procedimientos_solo_muestra_los_estudios_de_su_convenio(): void
    {
        $propio = $this->approvedStudy($this->payer, 'Convenio');
        $this->approvedStudy($this->publico, 'Publico');

        $this->actingAs($this->dependencia($this->payer))->get('/procedimientos')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('studies', 1)->where('studies.0.id', $propio->id));

        // Sin convenio asignado no ve nada.
        $this->actingAs($this->dependencia(null))->get('/procedimientos')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('studies', 0));

        // El admin sigue viendo todo.
        $this->actingAs($this->staff(UserRole::ADMIN, null))->get('/procedimientos')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('studies', 2));
    }

    public function test_el_pdf_de_otro_convenio_da_403(): void
    {
        $propio = $this->approvedStudy($this->payer, 'Convenio');
        $ajeno = $this->approvedStudy($this->publico, 'Publico');
        $dep = $this->dependencia($this->payer);

        $this->actingAs($dep)->get(route('studies.interpretations.pdf', $ajeno->id))->assertForbidden();
        $this->actingAs($dep)->get(route('interpretations.pdf', $ajeno->interpretations()->first()->id))->assertForbidden();
        $this->actingAs($dep)->get(route('studies.interpretations.pdf', $propio->id))->assertOk();
    }

    public function test_la_busqueda_de_pacientes_solo_ofrece_los_de_su_convenio_sin_contacto(): void
    {
        $this->approvedStudy($this->payer, 'Buscable');
        $this->approvedStudy($this->publico, 'Buscable');

        $res = $this->actingAs($this->dependencia($this->payer))
            ->getJson(route('interpretations.patients-search', ['q' => 'Buscable']))->assertOk();
        $this->assertCount(1, $res->json());
        $this->assertSame(1, $res->json('0.studies_count'));
        $this->assertArrayNotHasKey('phone_primary', $res->json('0'));
        $this->assertArrayNotHasKey('email', $res->json('0'));
    }

    public function test_fuera_de_su_consulta_todo_da_403(): void
    {
        $ajeno = $this->approvedStudy($this->publico, 'Publico');
        $propio = $this->approvedStudy($this->payer, 'Convenio');
        $dep = $this->dependencia($this->payer);

        foreach ([
            route('studies.dicom.index', $propio->id),
            route('studies.label.envelope', $propio->id),
            route('studies.label.cd', $ajeno->id),
            '/imagenes/estudios/'.$ajeno->id,
            '/main',
            '/patients',
            '/agenda',
            '/report-templates',
        ] as $url) {
            $this->actingAs($dep)->get($url)->assertForbidden();
        }
        $this->actingAs($dep)->post(route('interpretations.email', $propio->interpretations()->first()->id))->assertForbidden();
        $this->actingAs($dep)->post(route('procedures.diagnoses.store', $ajeno->id), ['code' => 'X'])->assertForbidden();
    }

    public function test_el_tablero_solo_cuenta_lo_de_su_convenio(): void
    {
        $this->approvedStudy($this->payer, 'Convenio');
        $this->approvedStudy($this->publico, 'Publico');
        $enProceso = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $enProceso->update(['payer_id' => $this->publico->id]);

        $this->actingAs($this->dependencia($this->payer))->get('/dashboard')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('enabled', ['cuenta_en_proceso', 'cuenta_aprobados_periodo', 'lista_cuenta_resultados'])
                ->where('catalog', fn ($c) => collect($c)->every(fn ($w) => ! empty($w['account'])))
                ->where('widgetData.cuenta_en_proceso.value', 0)
                ->has('widgetData.lista_cuenta_resultados.items', 1));

        // Aunque guarde widgets del centro en su tablero, no se le calculan.
        $dep = $this->dependencia($this->payer);
        $dep->forceFill(['dashboard_widgets' => ['pacientes_recientes', 'estudios_recientes', 'cuenta_en_proceso']])->save();
        $this->actingAs($dep)->get('/dashboard')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('enabled', ['cuenta_en_proceso'])->missing('widgetData.pacientes_recientes'));

        // Y a las cuentas internas no se les ofrecen los widgets de cuenta.
        $this->actingAs($this->staff(UserRole::ADMIN, null))->get('/dashboard')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('catalog', fn ($c) => collect($c)->every(fn ($w) => empty($w['account']))));
    }

    public function test_el_admin_liga_la_dependencia_a_su_convenio(): void
    {
        $admin = $this->staff(UserRole::ADMIN, null);
        $base = ['name' => 'Cuenta de convenio', 'username' => 'convenio_prueba', 'password' => 'secreto1',
            'role' => UserRole::DEPENDENCIA->value, 'branch_id' => $this->main->id, 'show_kpis' => 0, 'active' => 1];

        $this->actingAs($admin)->post(route('settings.users.store'), $base)->assertSessionHasErrors('payer_id');
        $this->actingAs($admin)->post(route('settings.users.store'), $base + ['payer_id' => $this->payer->id])->assertSessionHasNoErrors();
        $this->assertSame($this->payer->id, User::where('username', 'convenio_prueba')->first()->payer_id);
    }
}

<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Doctor;
use App\Models\Interpretation;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * MF-03: el rol DOCTOR es el «Médico referente» (el médico que refiere): ve los
 * estudios que ÉL envió, de cualquier sede, y el PDF de lo aprobado; sin caja ni nada más. Todo ficticio.
 */
class MedicoReferenteTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private Doctor $referente;

    private Doctor $otro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->referente = Doctor::create(['name' => 'Dr. Referente Ficticio', 'active' => true]);
        $this->otro = Doctor::create(['name' => 'Dra. Otra Ficticia', 'active' => true]);
    }

    private function cuenta(?Doctor $doctor): User
    {
        $user = $this->staff(UserRole::DOCTOR, null);
        $user->forceFill(['doctor_id' => $doctor?->id])->save();

        return $user;
    }

    private function estudio(Doctor $doctor, $branch, StudyStatus $status = StudyStatus::APROBADO, bool $aprobado = true): Study
    {
        $study = $this->studyIn($branch, $status);
        $study->update(['doctor_id' => $doctor->id]);
        Interpretation::create(['study_id' => $study->id, 'study_type_id' => $this->studyType->id, 'text' => 'Reporte ficticio',
            'kind' => 'oficial', 'is_current' => true, 'version' => 1,
            'status' => $aprobado ? StudyStatus::APROBADO->value : StudyStatus::EN_REVISION->value,
            'approved_at' => $aprobado ? now() : null]);

        return $study;
    }

    public function test_ve_solo_lo_que_envio_en_cualquier_sede_y_sin_borradores(): void
    {
        $suyo = $this->estudio($this->referente, $this->main);
        $suyoOtraSede = $this->estudio($this->referente, $this->other, StudyStatus::EN_REVISION, false);
        $this->estudio($this->otro, $this->main);

        $this->actingAs($this->cuenta($this->referente))->get('/procedimientos')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Interpretations')
                ->has('studies', 2)
                ->where('studies', fn ($s) => collect($s)->pluck('id')->sort()->values()->all() === collect([$suyo->id, $suyoOtraSede->id])->sort()->values()->all())
                ->where('studies', fn ($s) => collect($s)->firstWhere('id', $suyoOtraSede->id)['interpretations'] === []));

        $this->actingAs($this->cuenta(null))->get('/procedimientos')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('studies', 0));
    }

    public function test_pdf_de_lo_suyo_si_y_de_otros_no(): void
    {
        $suyo = $this->estudio($this->referente, $this->other);
        $ajeno = $this->estudio($this->otro, $this->main);
        $cuenta = $this->cuenta($this->referente);

        $this->actingAs($cuenta)->get(route('studies.interpretations.pdf', $suyo->id))->assertOk();
        $this->actingAs($cuenta)->get(route('studies.interpretations.pdf', $ajeno->id))->assertForbidden();
    }

    public function test_sin_caja_ni_operacion(): void
    {
        $suyo = $this->estudio($this->referente, $this->main);
        $cuenta = $this->cuenta($this->referente);

        foreach (['/main', '/corte', '/patients', '/agenda', '/finances', route('studies.dicom.index', $suyo->id),
            '/imagenes/estudios/'.$suyo->id] as $url) {
            $this->actingAs($cuenta)->get($url)->assertForbidden();
        }
        $this->actingAs($cuenta)->post(route('interpretations.email', $suyo->interpretations()->first()->id))->assertForbidden();
        $this->assertFalse($cuenta->can('cobrar'));
        $this->assertFalse($cuenta->can('editar'));
    }

    public function test_inicio_no_queda_vacio_y_el_menu_trae_procedimientos(): void
    {
        $this->estudio($this->referente, $this->main);
        $this->estudio($this->referente, $this->other, StudyStatus::EN_PROCESO, false);
        $this->estudio($this->otro, $this->main);

        $this->actingAs($this->cuenta($this->referente))->get('/dashboard')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('enabled', ['cuenta_en_proceso', 'cuenta_aprobados_periodo', 'lista_cuenta_resultados'])
                ->where('widgetData.cuenta_en_proceso.value', 1)
                ->has('widgetData.lista_cuenta_resultados.items', 1)
                ->where('auth.views', fn ($views) => $views['menu.interpretaciones'] === true)
                ->where('auth.can.consultar_interpretaciones', true));
    }

    public function test_el_admin_liga_la_cuenta_a_su_ficha(): void
    {
        $admin = $this->staff(UserRole::ADMIN, null);
        $base = ['name' => 'Dr. Referente Ficticio', 'username' => 'referente_prueba', 'password' => 'secreto1',
            'role' => UserRole::DOCTOR->value, 'show_kpis' => 0, 'active' => 1];

        $this->actingAs($admin)->post(route('settings.users.store'), $base)->assertSessionHasErrors('doctor_id');
        $this->actingAs($admin)->post(route('settings.users.store'), $base + ['doctor_id' => $this->referente->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($this->referente->id, User::where('username', 'referente_prueba')->first()->doctor_id);
        $this->assertSame('Médico referente', UserRole::DOCTOR->label());
    }
}

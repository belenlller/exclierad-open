<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Unidad activa en sesión (paso 2 del diseño de sucursales, patrón de otro sistema de la familia):
 * Admin y Dirección cambian de sede con el selector y la elección sobrevive a la navegación; el
 * personal de una sede nunca sale de la suya, ni con el selector ni con ?branch_id.
 */
class ActiveBranchTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    public function test_el_selector_persiste_en_sesion_y_filtra_la_agenda(): void
    {
        $admin = $this->staff(UserRole::ADMIN, $this->main);

        $this->actingAs($admin)->post(route('ui.active-branch'), ['branch_id' => $this->other->id])
            ->assertRedirect()->assertSessionHas('active_branch_id', (string) $this->other->id);

        // Sin ?branch_id, la agenda abre en la unidad elegida y la barra la muestra.
        $this->actingAs($admin)->get(route('agenda.index'))
            ->assertInertia(fn (Assert $page) => $page->where('selectedBranchId', $this->other->id)
                ->where('branchScope.active_id', $this->other->id)
                ->where('branchScope.sees_all', true)
                ->has('branchScope.branches', 2));

        // «Todas las unidades».
        $this->actingAs($admin)->post(route('ui.active-branch'), ['branch_id' => null])->assertSessionHas('active_branch_id', '');
        $this->actingAs($admin)->get(route('agenda.index'))
            ->assertInertia(fn (Assert $page) => $page->where('selectedBranchId', null)->where('branchScope.active_id', ''));
    }

    public function test_un_branch_id_explicito_de_quien_ve_todas_se_vuelve_la_seleccion(): void
    {
        $admin = $this->staff(UserRole::ADMIN, $this->main);

        $this->actingAs($admin)->get(route('agenda.index', ['branch_id' => $this->other->id]))
            ->assertSessionHas('active_branch_id', (string) $this->other->id);
    }

    public function test_el_personal_de_una_sede_no_activa_otra(): void
    {
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);

        $this->actingAs($recepcion)->post(route('ui.active-branch'), ['branch_id' => $this->other->id])->assertForbidden();
        $this->actingAs($recepcion)->get(route('agenda.index', ['branch_id' => $this->other->id]))
            ->assertSessionMissing('active_branch_id')
            ->assertInertia(fn (Assert $page) => $page->where('selectedBranchId', $this->main->id)
                ->where('branchScope.active_id', $this->main->id)
                ->where('branchScope.sees_all', false)
                ->where('branchScope.branches', fn ($b) => collect($b)->pluck('id')->all() === [$this->main->id]));

        // Aunque la sesión trajera otra unidad (p. ej. de un cambio de permisos), no la abre.
        $this->actingAs($recepcion)->withSession(['active_branch_id' => (string) $this->other->id])
            ->get(route('agenda.index'))
            ->assertInertia(fn (Assert $page) => $page->where('selectedBranchId', $this->main->id));
    }

    public function test_sin_unidad_ni_ver_todas_no_hay_seleccion_posible(): void
    {
        $sinUnidad = $this->staff(UserRole::RECEPCION, null);

        $this->actingAs($sinUnidad)->post(route('ui.active-branch'), ['branch_id' => null])->assertForbidden();
        $this->actingAs($sinUnidad)->post(route('ui.active-branch'), ['branch_id' => $this->main->id])->assertForbidden();
    }

    public function test_una_sede_historica_se_elige_para_consultar_pero_no_se_opera(): void
    {
        $admin = $this->staff(UserRole::ADMIN, $this->main);
        // Sede histórica (p. ej. la TC del sede histórica): inactiva, con sus estudios para consulta.
        $this->other->update(['active' => false, 'modules' => ['interpretacion']]);
        $viejo = $this->studyIn($this->other, StudyStatus::APROBADO, now()->subYear()->toDateTimeString());

        $this->actingAs($admin)->post(route('ui.active-branch'), ['branch_id' => $this->other->id])
            ->assertSessionHasNoErrors()->assertSessionHas('active_branch_id', (string) $this->other->id);

        // Se consulta: aparece en el selector como inactiva y la lista de trabajo muestra sus estudios.
        $this->actingAs($admin)->get(route('worklist'))
            ->assertInertia(fn (Assert $page) => $page->where('branchScope.active_id', $this->other->id)
                ->where('branchScope.branches.1.active', false)
                ->where('filters.branch_id', $this->other->id));

        // No se opera: ni citas (la agenda no la ofrece), ni cobros, ni reportes nuevos.
        $this->actingAs($admin)->get(route('agenda.index'))
            ->assertInertia(fn (Assert $page) => $page->where('branches', fn ($b) => collect($b)->pluck('id')->all() === [$this->main->id]));
        $this->actingAs($admin)->post(route('agenda.store'), $this->appointment($this->other))->assertSessionHasErrors('branch_id');
        $this->actingAs($admin)->post(route('payments.store'), [
            'study_ids' => [$viejo->id], 'discount_type' => 'pesos', 'discount_amount' => 0, 'payment_method' => 'efectivo',
        ])->assertSessionHasErrors('error');
        $this->actingAs($this->staff(UserRole::MEDICO, $this->main))->post(route('interpretations.store'), [
            'study_id' => $viejo->id, 'study_type_id' => $this->studyType->id, 'text' => '<p>Nuevo texto.</p>',
        ])->assertSessionHasErrors('study_id');
    }

    public function test_una_seleccion_fuera_de_su_alcance_vuelve_a_todas(): void
    {
        $admin = $this->staff(UserRole::ADMIN, $this->main);

        $this->actingAs($admin)->withSession(['active_branch_id' => '999999'])
            ->get(route('worklist'))
            ->assertInertia(fn (Assert $page) => $page->where('branchScope.active_id', '')->has('branchScope.branches', 2));
    }

    public function test_las_altas_no_toman_la_unidad_de_la_sesion(): void
    {
        $admin = $this->staff(UserRole::ADMIN, $this->main);

        // Con la otra unidad activa, una cita sin branch_id no se crea en ninguna.
        $data = $this->appointment($this->main);
        unset($data['branch_id']);
        $this->actingAs($admin)->withSession(['active_branch_id' => (string) $this->other->id])
            ->post(route('agenda.store'), $data)->assertSessionHasErrors('branch_id');
    }
}

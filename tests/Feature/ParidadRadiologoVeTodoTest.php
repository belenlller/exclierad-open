<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\RoleViewSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Paridad por nivel, punto 2 (PA-02, decisión de producto, 2026-10-24): el radiólogo ve todos los estudios del día,
 * no solo los suyos. Lo que aún no tiene radiólogo
 * asignado también aparece. Todo ficticio.
 */
class ParidadRadiologoVeTodoTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    /** @return list<int> ids de la bandeja de Procedimientos para el usuario (y filtro) dados */
    private function tray(User $user, array $query = []): array
    {
        $ids = [];
        $this->actingAs($user)->get('/interpretations?'.http_build_query($query))->assertOk()
            ->assertInertia(function (Assert $page) use (&$ids) {
                $ids = collect($page->toArray()['props']['studies'])->pluck('id')->sort()->values()->all();
            });

        return $ids;
    }

    public function test_el_radiologo_ve_los_suyos_los_ajenos_y_los_sin_asignar(): void
    {
        $yo = $this->user(UserRole::MEDICO);
        $otro = $this->user(UserRole::MEDICO);
        $service = $this->service('Cráneo simple');
        $mio = $this->study([$service], $yo);
        $ajeno = $this->study([$service], $otro);
        $sinAsignar = $this->study([$service]);

        $this->assertTrue(Gate::forUser($yo)->allows('ver-todos-estudios'));
        $this->assertSame([$mio->id, $ajeno->id, $sinAsignar->id], $this->tray($yo));

        // Filtro «Médico que interpreta»: el suyo y «Sin asignar».
        $this->assertSame([$mio->id], $this->tray($yo, ['medico_id' => $yo->id]));
        $this->assertSame([$sinAsignar->id], $this->tray($yo, ['medico_id' => 'sin-asignar']));
    }

    public function test_el_medico_externo_sigue_solo_con_lo_asignado(): void
    {
        $externo = $this->user(UserRole::DOCTOR_EXTERNO);
        $service = $this->service('Tórax');
        $suyo = $this->study([$service], $externo);
        $this->study([$service]);

        $this->assertFalse(Gate::forUser($externo)->allows('ver-todos-estudios'));
        $this->assertSame([$suyo->id], $this->tray($externo));
    }

    public function test_una_plantilla_del_rol_puede_volver_a_solo_mis_asignados(): void
    {
        RoleViewSetting::create(['role' => UserRole::MEDICO->value, 'view_key' => 'scope.todos_estudios', 'capability' => 'ver', 'enabled' => false]);
        $yo = $this->user(UserRole::MEDICO);
        $service = $this->service('Abdomen');
        $mio = $this->study([$service], $yo);
        $this->study([$service]);

        $this->assertSame([$mio->id], $this->tray($yo));
    }
}

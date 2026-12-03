<?php

namespace Tests\Feature\Seguridad;

use App\Enums\UserRole;
use App\Models\FormDraft;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-23: el autoguardado (PUT /drafts/{clave}) guardaba lo que llegara, de cualquier
 * tamaño y con cualquier clave. En el demo público, cualquier visitante podía llenar la base. Datos ficticios.
 */
class BorradoresConTopeTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    public function test_un_borrador_enorme_o_con_clave_rara_no_se_guarda(): void
    {
        $user = $this->staff(UserRole::RECEPCION, $this->main);

        $this->actingAs($user)->putJson('/drafts/agenda.cita', ['payload' => ['relleno' => str_repeat('A', 200000)]])
            ->assertStatus(413);
        $this->actingAs($user)->putJson('/drafts/'.str_repeat('k', 121), ['payload' => ['a' => 1]])->assertNotFound();
        $this->actingAs($user)->putJson('/drafts/'.rawurlencode('clave con espacios'), ['payload' => ['a' => 1]])->assertNotFound();
        $this->assertSame(0, FormDraft::count());

        // Lo normal se sigue guardando y leyendo.
        $this->actingAs($user)->putJson('/drafts/expediente.nota.42', ['payload' => ['texto' => 'Borrador ficticio']])
            ->assertOk()->assertJson(['saved' => true]);
        $this->actingAs($user)->getJson('/drafts/expediente.nota.42')->assertJsonPath('payload.texto', 'Borrador ficticio');
    }
}

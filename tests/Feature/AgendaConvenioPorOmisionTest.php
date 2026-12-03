<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Payer;
use App\Models\Study;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * PV-03: la cita rápida no trae por omisión el primer convenio alfabético (p. ej. «AGMuebles»); sin
 * convenio elegido la cita es de paciente particular («Público en General»). Todo ficticio.
 */
class AgendaConvenioPorOmisionTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    public function test_pv03_sin_convenio_la_cita_es_particular(): void
    {
        Payer::create(['name' => 'AAA Convenio Ficticio', 'active' => true]);
        $publico = Payer::create(['name' => 'Público en General', 'active' => true]);
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);

        $this->actingAs($recepcion)->post(route('agenda.store'), $this->appointment($this->main, ['payer_id' => null]))
            ->assertSessionHasNoErrors();
        $this->assertSame($publico->id, Study::firstOrFail()->payer_id);

        $vue = (string) file_get_contents(resource_path('js/Pages/Agenda.vue'));
        $this->assertStringContainsString('payer_id: publicPayerId(),', $vue);
        $this->assertStringNotContainsString('payer_id: props.payers[0]?.id', $vue);
    }
}

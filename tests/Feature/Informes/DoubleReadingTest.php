<?php

namespace Tests\Feature\Informes;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\InterpretationReading;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Cédula 127: en mastografía el reporte no queda firmado hasta tener dos lecturas concordantes de
 * médicos distintos; con discrepancia, un tercer médico valida a una de las dos. La regla de una
 * interpretación vigente por (estudio, tipo) no cambia.
 */
class DoubleReadingTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    private function mammo(): array
    {
        $service = $this->service('Mastografía bilateral');
        $service->update(['double_reading' => true]);
        $a = $this->user(UserRole::MEDICO);
        $study = $this->study([$service], $a);
        $this->saveReport($a, $study, $service, 'Mamas heterogéneamente densas sin lesiones.');

        return [$service, $study, $a];
    }

    private function read($user, $study, $service, array $body)
    {
        return $this->actingAs($user)->postJson(route('informes.readings.store', [$study->id, $service->id]), $body);
    }

    public function test_sin_dos_lecturas_no_se_firma(): void
    {
        [$service, $study, $a] = $this->mammo();
        $this->approveReport($a, $this->current($study, $service))->assertSessionHas('error');
        $this->assertNotSame(StudyStatus::APROBADO->value, (int) $this->current($study, $service)->status);

        $this->read($a, $study, $service, ['category' => '2'])->assertOk()->assertJsonPath('state', 'pendiente');
        $this->approveReport($a, $this->current($study, $service))->assertSessionHas('error');
    }

    public function test_dos_lecturas_concordantes_permiten_firmar(): void
    {
        [$service, $study, $a] = $this->mammo();
        $b = $this->user(UserRole::MEDICO);
        $this->read($a, $study, $service, ['category' => '2'])->assertOk();
        $this->read($b, $study, $service, ['category' => '2'])->assertOk()
            ->assertJsonPath('state', 'concordante')->assertJsonPath('can_sign', true)->assertJsonPath('final_category', '2');

        $this->approveReport($a, $this->current($study, $service))->assertSessionHasNoErrors()->assertSessionMissing('error');
        $report = $this->current($study, $service);
        $this->assertSame(StudyStatus::APROBADO->value, (int) $report->status);
        $log = AuditLog::where('action', 'INTERPRETATION_APPROVED')->where('model_id', $report->id)->firstOrFail();
        $this->assertSame('2', $log->new_values['birads']);
        // Ya firmado, no se registran más lecturas.
        $this->read($b, $study, $service, ['category' => '3'])->assertStatus(422);
    }

    public function test_discrepancia_severa_la_dirime_un_tercero(): void
    {
        [$service, $study, $a] = $this->mammo();
        $b = $this->user(UserRole::MEDICO);
        $c = $this->user(UserRole::RADIOLOGO_MAESTRO);
        $this->read($a, $study, $service, ['category' => '2'])->assertOk();
        $this->read($b, $study, $service, ['category' => '4B'])->assertOk()
            ->assertJsonPath('state', 'discrepancia_severa')->assertJsonPath('can_sign', false);
        $this->approveReport($a, $this->current($study, $service))->assertSessionHas('error');

        // El tercero debe elegir a cuál valida.
        $this->read($c, $study, $service, ['category' => '3'])->assertStatus(422);
        $readingB = InterpretationReading::where('user_id', $b->id)->where('is_current', true)->firstOrFail();
        $this->read($c, $study, $service, ['category' => '', 'validates_reading_id' => $readingB->id])->assertStatus(422);
        $this->read($c, $study, $service, ['category' => 'X', 'validates_reading_id' => $readingB->id])->assertStatus(422);
        $this->read($c, $study, $service, ['category' => '4B', 'validates_reading_id' => $readingB->id])->assertOk()
            ->assertJsonPath('state', 'dirimida')->assertJsonPath('final_category', '4B');

        $this->approveReport($c, $this->current($study, $service))->assertSessionMissing('error');
        $this->assertSame(StudyStatus::APROBADO->value, (int) $this->current($study, $service)->status);
        // Un cuarto médico ya no entra.
        $d = $this->user(UserRole::MEDICO);
        $this->read($d, $study, $service, ['category' => '2'])->assertStatus(422);
    }

    public function test_discrepancia_menor_se_concilia_cambiando_la_lectura_y_queda_historial(): void
    {
        [$service, $study, $a] = $this->mammo();
        $b = $this->user(UserRole::MEDICO);
        $this->read($a, $study, $service, ['category' => '1'])->assertOk();
        $this->read($b, $study, $service, ['category' => '2'])->assertOk()->assertJsonPath('state', 'discrepancia');
        $this->read($a, $study, $service, ['category' => '2'])->assertOk()->assertJsonPath('state', 'concordante');

        // La lectura anterior queda en el historial con is_current = NULL, nunca false.
        $history = InterpretationReading::where('user_id', $a->id)->orderBy('id')->get();
        $this->assertCount(2, $history);
        $this->assertNull($history[0]->getRawOriginal('is_current'));
        $this->assertSame(1, $history[1]->round);
        // Sigue habiendo una sola interpretación vigente del servicio.
        $this->assertSame(1, \App\Models\Interpretation::where('study_id', $study->id)->where('is_current', true)->count());
    }

    public function test_el_residente_no_registra_lectura_y_el_servicio_sin_doble_lectura_no_cambia(): void
    {
        [$service, $study] = $this->mammo();
        $this->read($this->user(UserRole::RADIOLOGO_RESIDENTE), $study, $service, ['category' => '2'])->assertForbidden();
        $this->read($this->user(UserRole::RECEPCION), $study, $service, ['category' => '2'])->assertForbidden();

        $torax = $this->service('Tórax');
        $m = $this->user(UserRole::MEDICO);
        $other = $this->study([$torax], $m);
        $this->saveReport($m, $other, $torax, 'Normal.');
        $this->read($m, $other, $torax, ['category' => '2'])->assertStatus(422);
        $this->approveReport($m, $this->current($other, $torax))->assertSessionMissing('error');
        $this->assertSame(StudyStatus::APROBADO->value, (int) $this->current($other, $torax)->status);
    }

    public function test_solo_quien_gestiona_catalogos_marca_la_doble_lectura(): void
    {
        $service = $this->service('Mastografía de tamizaje');
        $this->actingAs($this->user(UserRole::MEDICO))->post(route('informes.doble-lectura'), ['study_type_id' => $service->id, 'enabled' => true])->assertForbidden();
        $this->actingAs($this->user(UserRole::ADMIN))->post(route('informes.doble-lectura'), ['study_type_id' => $service->id, 'enabled' => true])->assertRedirect();
        $this->assertTrue((bool) $service->fresh()->double_reading);
    }
}

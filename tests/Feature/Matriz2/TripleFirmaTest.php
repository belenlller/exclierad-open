<?php

namespace Tests\Feature\Matriz2;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Interpretation;
use App\Models\InterpretationSignature;
use App\Models\StudyType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Matriz 2, renglón 60: triple firma configurable por servicio, sobre el modelo maestro y residente
 * (SigningProfile), sin roles nuevos. Quién puede firmar cada nivel y quién no.
 */
class TripleFirmaTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    private function levels(StudyType $service, int $levels): void
    {
        $service->forceFill(['report_signature_levels' => $levels])->save();
    }

    private function signAs($user, Interpretation $i, string $level)
    {
        return $this->actingAs($user)->post(route($level === 'elaboracion' ? 'informes.signatures.elaboration' : 'informes.signatures.review', $i->id),
            ['signature_ack' => 1], ['Accept' => 'application/json']);
    }

    public function test_tres_firmas_elabora_revisa_y_aprueba_el_maestro(): void
    {
        $autor = $this->user(UserRole::MEDICO);
        $revisor = $this->user(UserRole::MEDICO);
        $maestro = $this->user(UserRole::RADIOLOGO_MAESTRO);
        $admin = $this->user(UserRole::ADMIN);
        $service = $this->service('Resonancia de rodilla');
        $this->levels($service, 3);
        $study = $this->study([$service], $autor);
        $this->saveReport($autor, $study, $service, 'Menisco medial íntegro.');
        $report = $this->current($study, $service);

        // Sin firmas no se aprueba, ni siquiera el maestro o el admin.
        $this->approveReport($maestro, $report)->assertSessionHas('error');
        $this->approveReport($admin, $report)->assertSessionHas('error');
        $this->signAs($revisor, $report, 'revision')->assertForbidden(); // primero la elaboración

        // Elaboración: solo el autor de la versión. Recepción y técnico ni llegan (middleware).
        $this->signAs($revisor, $report, 'elaboracion')->assertForbidden();
        $this->signAs($maestro, $report, 'elaboracion')->assertForbidden();
        $this->signAs($this->user(UserRole::RECEPCION), $report, 'elaboracion')->assertForbidden();
        $this->signAs($this->user(UserRole::TECNICO), $report, 'elaboracion')->assertForbidden();
        $this->signAs($autor, $report, 'elaboracion')->assertCreated()->assertJsonPath('elaboracion.user', $autor->name);
        $this->signAs($autor, $report, 'elaboracion')->assertForbidden(); // ya firmada

        // Revisión: un médico con perfil de firma distinto del autor. El residente no.
        $this->signAs($autor, $report, 'revision')->assertForbidden();
        $this->signAs($this->user(UserRole::RADIOLOGO_RESIDENTE), $report, 'revision')->assertForbidden();
        $this->signAs($this->user(UserRole::RECEPCION), $report, 'revision')->assertForbidden();
        $this->approveReport($maestro, $report)->assertSessionHas('error'); // falta la revisión
        $this->signAs($revisor, $report, 'revision')->assertCreated();

        // Aprobación: un radiólogo maestro distinto de los dos anteriores. El admin y el autor no.
        $this->approveReport($admin, $report)->assertSessionHas('error');
        $this->approveReport($autor, $report)->assertSessionHas('error');
        $this->assertNotSame(StudyStatus::APROBADO->value, (int) $report->fresh()->status);
        $this->approveReport($maestro, $report)->assertSessionHas('success');
        $this->assertSame(StudyStatus::APROBADO->value, (int) $report->fresh()->status);
        $this->assertSame($maestro->id, (int) $report->fresh()->approved_by);
        $this->assertSame(1, AuditLog::where('action', 'INTERPRETATION_SIGNED_ELABORATION')->count());
        $this->assertSame(1, AuditLog::where('action', 'INTERPRETATION_SIGNED_REVIEW')->count());

        // El PDF lo dice.
        $html = app(\App\Services\InterpretationPdfService::class)->html($study->fresh(), collect([$report->fresh()]));
        $this->assertStringContainsString('Elaboró (firma)', $html);
        $this->assertStringContainsString('Revisó (firma)', $html);
    }

    /**
     * Integración 2.0: la triple firma convive con la doble lectura (cédula 127) y con los niveles maestro y
     * residente. Con lecturas concordantes y elaboración y revisión firmadas, el lector que no es maestro no
     * aprueba (lo pide la triple firma) y el maestro sí (cumple las dos reglas).
     */
    public function test_tres_firmas_con_doble_lectura_aprueba_solo_el_maestro(): void
    {
        $autor = $this->user(UserRole::MEDICO);
        $lector = $this->user(UserRole::MEDICO);
        $maestro = $this->user(UserRole::RADIOLOGO_MAESTRO);
        $service = $this->service('Mastografía bilateral');
        $service->update(['double_reading' => true]);
        $this->levels($service, 3);
        $study = $this->study([$service], $autor);
        $this->saveReport($autor, $study, $service, 'Mamas heterogéneamente densas sin lesiones.');
        $report = $this->current($study, $service);

        $this->signAs($autor, $report, 'elaboracion')->assertCreated();
        $this->signAs($lector, $report, 'revision')->assertCreated();
        // Sin las dos lecturas, ni el maestro aprueba.
        $this->approveReport($maestro, $report)->assertSessionHas('error');

        foreach ([$autor, $lector] as $quien) {
            $this->actingAs($quien)->postJson(route('informes.readings.store', [$study->id, $service->id]), ['category' => '2'])->assertOk();
        }
        // El lector cuenta para la doble lectura, pero la triple firma pide un maestro distinto de los firmantes.
        // (al lector lo detiene la política o la triple firma; ninguno de los dos aprueba).
        $r = $this->approveReport($lector, $report);
        $this->assertTrue($r->status() === 403 || session()->has('error'), 'el lector no aprueba');
        $this->approveReport($autor, $report)->assertSessionHas('error');
        $this->assertNotSame(StudyStatus::APROBADO->value, (int) $report->fresh()->status);
        $this->approveReport($maestro, $report)->assertSessionHas('success');
        $this->assertSame(StudyStatus::APROBADO->value, (int) $report->fresh()->status);
    }

    public function test_corregir_crea_otra_version_y_pide_las_firmas_de_nuevo(): void
    {
        $autor = $this->user(UserRole::MEDICO);
        $revisor = $this->user(UserRole::MEDICO);
        $maestro = $this->user(UserRole::RADIOLOGO_MAESTRO);
        $service = $this->service('Tomografía de tórax');
        $this->levels($service, 3);
        $study = $this->study([$service], $autor);
        $this->saveReport($autor, $study, $service, 'Versión uno.');
        $v1 = $this->current($study, $service);
        $this->signAs($autor, $v1, 'elaboracion')->assertCreated();
        $this->signAs($revisor, $v1, 'revision')->assertCreated();

        $this->saveReport($autor, $study, $service, 'Versión dos, corregida.');
        $v2 = $this->current($study, $service);
        $this->assertNotSame($v1->id, $v2->id);
        $this->approveReport($maestro, $v2)->assertSessionHas('error');
        $this->signAs($revisor, $v1, 'revision')->assertForbidden(); // la versión vieja ya no se firma
        $this->assertSame(2, InterpretationSignature::count());
    }

    public function test_dos_firmas_elabora_el_autor_y_aprueba_otro_medico(): void
    {
        $asignado = $this->user(UserRole::MEDICO);
        $autor = $this->user(UserRole::MEDICO);
        $service = $this->service('Ultrasonido renal');
        $this->levels($service, 2);
        $study = $this->study([$service], $asignado);
        // El autor es otro médico; con «ver todos» escribe en un estudio asignado a otro.
        $this->saveReport($autor, $study, $service, 'Riñones de tamaño normal.');
        $report = $this->current($study, $service);
        $this->assertNotNull($report);

        $this->approveReport($asignado, $report)->assertSessionHas('error'); // falta la elaboración
        $this->signAs($asignado, $report, 'elaboracion')->assertForbidden();
        $this->signAs($autor, $report, 'revision')->assertForbidden(); // el servicio no pide revisión
        $this->signAs($autor, $report, 'elaboracion')->assertCreated();
        $this->approveReport($asignado, $report)->assertSessionHas('success');
    }

    public function test_con_una_firma_todo_sigue_igual_y_no_hay_firmas_intermedias(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $service = $this->service('Rayos X de mano');
        $study = $this->study([$service], $medico);
        $this->saveReport($medico, $study, $service, 'Sin fracturas.');
        $report = $this->current($study, $service);
        $this->signAs($medico, $report, 'elaboracion')->assertForbidden();
        $this->approveReport($medico, $report)->assertSessionHas('success');
    }

    public function test_el_residente_cuenta_como_elaboracion_con_su_transcripcion_firmada(): void
    {
        $residente = $this->user(UserRole::RADIOLOGO_RESIDENTE);
        $maestro = $this->user(UserRole::RADIOLOGO_MAESTRO);
        $service = $this->service('Mastografía');
        $this->levels($service, 2);
        $study = $this->study([$service], $maestro);
        $this->saveReport($residente, $study, $service, 'Transcripción del residente.');
        $practice = Interpretation::where('kind', 'practica')->firstOrFail();
        $this->actingAs($residente)->post(route('informes.transcription.sign', $practice->id))->assertSessionHas('success');
        $this->actingAs($maestro)->post(route('interpretations.grade', $practice->id), ['grade' => 90, 'corrected_text' => 'Texto oficial del maestro.']);
        $official = $this->current($study, $service);
        $this->assertSame($practice->id, (int) $official->practice_source_id);

        $state = $this->actingAs($maestro)->getJson(route('informes.signatures', $official->id))->assertOk();
        $this->assertSame($residente->name, $state->json('elaboracion.user'));
        $this->approveReport($maestro, $official)->assertSessionHas('success');
    }

    public function test_cuantas_firmas_pide_cada_servicio_lo_decide_quien_gestiona_catalogos(): void
    {
        $service = $this->service('Densitometría');
        $this->actingAs($this->user(UserRole::MEDICO))->post(route('informes.signatures.config'), ['study_type_id' => $service->id, 'levels' => 3])->assertForbidden();
        $this->actingAs($this->user(UserRole::RADIOLOGO_MAESTRO))->post(route('informes.signatures.config'), ['study_type_id' => $service->id, 'levels' => 3])->assertForbidden();
        $admin = $this->user(UserRole::ADMIN);
        $this->actingAs($admin)->post(route('informes.signatures.config'), ['study_type_id' => $service->id, 'levels' => 4])->assertSessionHasErrors('levels');
        $this->actingAs($admin)->post(route('informes.signatures.config'), ['study_type_id' => $service->id, 'levels' => 3])->assertSessionHas('success');
        $this->assertSame(3, (int) $service->fresh()->report_signature_levels);
        $this->actingAs($admin)->post(route('informes.signatures.config'), ['study_type_id' => $service->id, 'levels' => 1]);
        $this->assertNull($service->fresh()->report_signature_levels);
        $this->assertSame(2, AuditLog::where('action', 'REPORT_SIGNATURE_LEVELS_CONFIG')->count());
    }
}

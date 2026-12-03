<?php

namespace Tests\Feature\Informes;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Interpretation;
use App\Models\InterpretationReading;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Cédula 119, 126 y quién firma en la 127, con el modelo maestro y residente (decisión de producto, 
 * 2026-11-19). Nivel 1: el residente, sin perfil de firma, firma su transcripción y la deja por validar.
 * Nivel 2: el maestro la valida y firma. Doble lectura: dos médicos distintos con perfil de firma; el
 * tercero, un maestro; firma el informe un lector que cuenta o el maestro.
 */
class SignatureLevelsTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    private function practiceCase(): array
    {
        $residente = $this->user(UserRole::RADIOLOGO_RESIDENTE);
        $medico = $this->user(UserRole::MEDICO);
        $maestro = $this->user(UserRole::RADIOLOGO_MAESTRO);
        $service = $this->service('Tórax PA');
        $study = $this->study([$service], $medico);
        $this->saveReport($residente, $study, $service, 'Transcripción del residente: tórax sin alteraciones.');
        $practice = Interpretation::where('kind', 'practica')->firstOrFail();

        return compact('residente', 'medico', 'maestro', 'service', 'study', 'practice');
    }

    private function sign($user, Interpretation $i)
    {
        return $this->actingAs($user)->post(route('informes.transcription.sign', $i->id));
    }

    public function test_nivel_1_solo_lo_firma_el_residente_autor_y_queda_por_validar(): void
    {
        ['residente' => $r, 'medico' => $m, 'maestro' => $t, 'practice' => $p, 'study' => $study, 'service' => $service] = $this->practiceCase();
        $this->assertNull($this->current($study, $service), 'El residente no crea reporte oficial');

        $this->sign($m, $p)->assertForbidden();
        $this->sign($t, $p)->assertForbidden();
        $this->sign($this->user(UserRole::RADIOLOGO_RESIDENTE), $p)->assertForbidden();
        $this->sign($this->user(UserRole::RECEPCION), $p)->assertForbidden();

        $this->sign($r, $p)->assertRedirect()->assertSessionHas('success');
        $this->assertNotNull($p->fresh()->transcription_signed_at);
        $log = AuditLog::where('action', 'TRANSCRIPTION_SIGNED')->firstOrFail();
        $this->assertSame(1, $log->new_values['level']);
        $this->assertSame(64, strlen($log->new_values['content_sha256']));
        $this->assertSame(StudyStatus::REVISADO, $study->fresh()->status);

        // Firmada, ya no se edita: el siguiente guardado nace como versión nueva.
        $this->saveReport($r, $study, $service, 'Corrección del residente.');
        $this->assertSame('Transcripción del residente: tórax sin alteraciones.', $p->fresh()->text);
        $this->assertSame(2, Interpretation::where('kind', 'practica')->count());
        $this->sign($r, $p)->assertSessionHas('error');
    }

    public function test_el_residente_no_puede_dejar_firmado_un_informe(): void
    {
        ['residente' => $r, 'medico' => $m, 'practice' => $p, 'study' => $study, 'service' => $service] = $this->practiceCase();
        $this->sign($r, $p);
        $this->approveReport($r, $p)->assertForbidden();
        $this->saveReport($m, $study, $service, 'Borrador del médico.');
        $this->approveReport($r, $this->current($study, $service))->assertForbidden();
        $this->actingAs($r)->post(route('interpretations.grade', $p->id), ['grade' => 100, 'corrected_text' => 'x'])->assertForbidden();
        $this->assertSame(0, Interpretation::where('status', StudyStatus::APROBADO->value)->count());
        $this->assertNotSame(StudyStatus::APROBADO, $study->fresh()->status);
    }

    public function test_nivel_2_lo_transcrito_por_el_residente_lo_valida_y_firma_el_maestro(): void
    {
        ['residente' => $r, 'medico' => $m, 'maestro' => $t, 'practice' => $p, 'study' => $study, 'service' => $service] = $this->practiceCase();
        $this->sign($r, $p);
        // El maestro adopta la transcripción como base del reporte oficial.
        $this->actingAs($t)->post(route('interpretations.store'), [
            'study_id' => $study->id, 'study_type_id' => $service->id, 'text' => $p->text, 'practice_source_id' => $p->id,
        ])->assertSessionHasNoErrors();
        $official = $this->current($study, $service);
        $this->assertSame($p->id, $official->practice_source_id);

        // El radiólogo asignado no valida lo del residente; el admin supervisor y el maestro sí.
        $this->approveReport($m, $official)->assertForbidden();
        $this->approveReport($t, $official)->assertSessionMissing('error')->assertSessionHasNoErrors();
        $official->refresh();
        $this->assertSame(StudyStatus::APROBADO->value, (int) $official->status);
        $this->assertSame($t->id, $official->approved_by);
        $this->assertNotNull($official->practiceSource->transcription_signed_at, 'Quedan los dos niveles: transcripción y validación');

        // El PDF dice quién transcribió y quién validó (se lee con pdftotext si está instalado).
        $pdf = $this->actingAs($t)->get(route('interpretations.pdf', $official->id))->assertOk()->getContent();
        if (is_executable('/opt/homebrew/bin/pdftotext')) {
            $file = tempnam(sys_get_temp_dir(), 'pdf');
            file_put_contents($file, $pdf);
            $text = shell_exec('/opt/homebrew/bin/pdftotext '.escapeshellarg($file).' -');
            unlink($file);
            $this->assertStringContainsString('TRANSCRIBIÓ (SIN PERFIL DE FIRMA)', $text);
            $this->assertStringContainsString($r->name, $text);
            $this->assertStringContainsString($t->name, $text);
        }
    }

    public function test_un_medico_con_perfil_de_firma_firma_su_propio_informe_en_un_solo_paso(): void
    {
        $m = $this->user(UserRole::MEDICO);
        $service = $this->service('Abdomen');
        $study = $this->study([$service], $m);
        $this->saveReport($m, $study, $service, 'Normal.');
        $report = $this->current($study, $service);
        // Su informe no es una transcripción: no hay nivel 1 que firmar.
        $this->sign($m, $report)->assertForbidden();
        $this->approveReport($m, $report)->assertSessionMissing('error');
        $this->assertSame(StudyStatus::APROBADO->value, (int) $report->fresh()->status);
    }

    public function test_doble_lectura_exige_dos_firmantes_distintos_con_perfil_de_firma(): void
    {
        $service = $this->service('Mastografía bilateral');
        $service->update(['double_reading' => true]);
        $a = $this->user(UserRole::MEDICO);
        $b = $this->user(UserRole::MEDICO);
        $c = $this->user(UserRole::MEDICO);
        $t = $this->user(UserRole::RADIOLOGO_MAESTRO);
        $admin = $this->user(UserRole::ADMIN);
        $study = $this->study([$service], $a);
        $this->saveReport($a, $study, $service, 'Mamas densas.');
        $read = fn ($u, array $b) => $this->actingAs($u)->postJson(route('informes.readings.store', [$study->id, $service->id]), $b);

        // Sin perfil de médico firmante no se lee: residente, recepción ni admin.
        $read($this->user(UserRole::RADIOLOGO_RESIDENTE), ['category' => '2'])->assertForbidden();
        $read($this->user(UserRole::TECNICO), ['category' => '2'])->assertForbidden();
        $read($admin, ['category' => '2'])->assertForbidden();

        // El mismo médico dos veces no hace dos lecturas: reemplaza la suya.
        $read($a, ['category' => '2'])->assertOk();
        $read($a, ['category' => '2'])->assertOk()->assertJsonPath('state', 'pendiente');
        $this->assertSame(1, InterpretationReading::where('is_current', true)->count());

        // Discrepancia: un médico no dirime, un maestro sí.
        $read($b, ['category' => '4C'])->assertOk()->assertJsonPath('state', 'discrepancia_severa');
        $readA = InterpretationReading::where('user_id', $a->id)->where('is_current', true)->firstOrFail();
        $read($c, ['category' => '2', 'validates_reading_id' => $readA->id])->assertStatus(422);
        $read($t, ['category' => '2', 'validates_reading_id' => $readA->id])->assertOk()->assertJsonPath('state', 'dirimida');

        // Firma: no el lector descartado, ni otro médico, ni el admin; sí el validado o el maestro.
        $report = $this->current($study, $service);
        $this->approveReport($b, $report)->assertForbidden(); // no es el asignado (policy)
        $this->approveReport($admin, $report)->assertSessionHas('error');
        $this->assertNotSame(StudyStatus::APROBADO->value, (int) $report->fresh()->status);
        $this->approveReport($a, $report)->assertSessionMissing('error');
        $this->assertSame(StudyStatus::APROBADO->value, (int) $report->fresh()->status);
    }

    public function test_doble_lectura_concordante_no_la_firma_quien_no_leyo(): void
    {
        $service = $this->service('Mastografía de tamizaje');
        $service->update(['double_reading' => true]);
        $a = $this->user(UserRole::MEDICO);
        $b = $this->user(UserRole::MEDICO);
        $t = $this->user(UserRole::RADIOLOGO_MAESTRO);
        $admin = $this->user(UserRole::ADMIN);
        $study = $this->study([$service], $a);
        $this->saveReport($a, $study, $service, 'Mamas grasas.');
        $this->actingAs($a)->postJson(route('informes.readings.store', [$study->id, $service->id]), ['category' => '1'])->assertOk();
        $this->actingAs($b)->postJson(route('informes.readings.store', [$study->id, $service->id]), ['category' => '1'])->assertOk()
            ->assertJsonPath('state', 'concordante');

        $report = $this->current($study, $service);
        $this->approveReport($admin, $report)->assertSessionHas('error');
        $this->approveReport($t, $report)->assertSessionMissing('error');
        $this->assertSame(StudyStatus::APROBADO->value, (int) $report->fresh()->status);
    }
}

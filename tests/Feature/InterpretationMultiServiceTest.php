<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Mail\InterpretationResultMail;
use App\Models\AuditLog;
use App\Models\Interpretation;
use App\Services\InterpretationPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * P1 (evaluación funcional §2.3): un estudio con varios servicios lleva UNA interpretación por
 * servicio, como en el sistema anterior. Antes la pantalla tomaba siempre el primer servicio y un
 * estudio de tórax + abdomen se quedaba con un solo reporte.
 *
 *  - La bandeja manda los servicios del estudio y la interpretación vigente de cada uno.
 *  - Guardar y aprobar trabajan por (estudio, servicio): versionar uno no toca al otro.
 *  - El estudio queda APROBADO (entra a entrega) solo cuando todos sus servicios interpretables
 *    tienen su reporte aprobado.
 *  - PDF por servicio y uno combinado; el correo y el portal entregan todos los aprobados.
 */
class InterpretationMultiServiceTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    public function test_la_bandeja_manda_una_pestana_por_servicio_con_su_reporte(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        [$torax, $abdomen] = [$this->service('Tórax simple'), $this->service('Abdomen superior')];
        $insumo = $this->service('Medio de contraste', interpretable: false);
        $study = $this->study([$torax, $abdomen, $insumo], $medico);
        $this->saveReport($medico, $study, $abdomen, 'Abdomen sin alteraciones.')->assertSessionHasNoErrors();

        $this->actingAs($medico)->get(route('interpretations.legacy'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Interpretations')
                ->where('studies.0.report_services', [
                    ['id' => $torax->id, 'name' => 'Tórax simple'],
                    ['id' => $abdomen->id, 'name' => 'Abdomen superior'],
                ])
                ->where('studies.0.interpretations.0.study_type_id', $abdomen->id)
                ->where('studies.0.interpretations.0.text', 'Abdomen sin alteraciones.')
                ->where('approval.supervisor', false));
    }

    public function test_cada_servicio_guarda_y_versiona_su_propia_interpretacion(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        [$torax, $abdomen] = [$this->service('Tórax simple'), $this->service('Abdomen superior')];
        $study = $this->study([$torax, $abdomen], $medico);

        $this->saveReport($medico, $study, $torax, 'Tórax v1.')->assertSessionHasNoErrors();
        $this->saveReport($medico, $study, $abdomen, 'Abdomen v1.')->assertSessionHasNoErrors();
        $this->saveReport($medico, $study, $torax, 'Tórax v2.')->assertSessionHasNoErrors();

        $this->assertSame('Tórax v2.', $this->current($study, $torax)->text);
        $this->assertSame(2, (int) $this->current($study, $torax)->version);
        $this->assertSame('Abdomen v1.', $this->current($study, $abdomen)->text, 'Versionar tórax no toca abdomen.');
        $this->assertSame(1, (int) $this->current($study, $abdomen)->version);
        $this->assertSame(2, Interpretation::where('study_id', $study->id)->where('is_current', true)->count());
    }

    public function test_no_se_interpreta_un_servicio_que_no_es_del_estudio(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study([$this->service('Tórax simple')], $medico);
        $ajeno = $this->service('Cráneo simple');

        $this->saveReport($medico, $study, $ajeno, 'No debe guardarse.')->assertSessionHasErrors('study_type_id');
        $this->assertSame(0, Interpretation::count());
    }

    public function test_el_estudio_se_aprueba_hasta_que_todos_sus_servicios_lo_estan(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        [$torax, $abdomen] = [$this->service('Tórax simple'), $this->service('Abdomen superior')];
        $insumo = $this->service('Medio de contraste', interpretable: false);
        $study = $this->study([$torax, $abdomen, $insumo], $medico);
        $this->saveReport($medico, $study, $torax, 'Tórax normal.');
        $this->saveReport($medico, $study, $abdomen, 'Abdomen normal.');

        $this->approveReport($medico, $this->current($study, $torax))->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::EN_REVISION, $study->fresh()->status, 'Falta el abdomen: no entra a entrega.');

        $this->approveReport($medico, $this->current($study, $abdomen))->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::APROBADO, $study->fresh()->status, 'El insumo no interpretable no bloquea.');
    }

    public function test_un_servicio_sin_reporte_tambien_bloquea_la_entrega(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        [$torax, $abdomen] = [$this->service('Tórax simple'), $this->service('Abdomen superior')];
        $study = $this->study([$torax, $abdomen], $medico);
        $this->saveReport($medico, $study, $torax, 'Tórax normal.');

        $this->approveReport($medico, $this->current($study, $torax))->assertSessionHasNoErrors();

        $this->assertSame(StudyStatus::EN_REVISION, $study->fresh()->status);
    }

    public function test_pdf_por_servicio_y_pdf_combinado(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        [$torax, $abdomen] = [$this->service('Tórax simple'), $this->service('Abdomen superior')];
        $study = $this->study([$torax, $abdomen], $medico);
        $this->saveReport($medico, $study, $torax, 'Campos pulmonares limpios.');
        $this->saveReport($medico, $study, $abdomen, 'Hígado de tamaño normal.');
        $this->approveReport($medico, $this->current($study, $torax));
        $pdf = app(InterpretationPdfService::class);

        // Por servicio: solo el suyo.
        $single = $pdf->html($study, collect([$this->current($study, $torax)]));
        $this->assertStringContainsString('Campos pulmonares limpios.', $single);
        $this->assertStringNotContainsString('Hígado de tamaño normal.', $single);
        $this->actingAs($medico)->get(route('interpretations.pdf', $this->current($study, $abdomen)->id))
            ->assertOk()->assertHeader('content-type', 'application/pdf');

        // Combinado: los dos, en el orden del estudio, cada uno con su firma; el borrador va marcado.
        $combined = $pdf->html($study, $pdf->currentFor($study));
        $this->assertTrue(strpos($combined, 'Campos pulmonares limpios.') < strpos($combined, 'Hígado de tamaño normal.'));
        $this->assertSame(2, substr_count($combined, 'class="signature-section"'));
        $this->assertSame(1, substr_count($combined, 'BORRADOR: sin validez'));
        $this->assertStringContainsString('page-break-before: always', $combined);

        $this->actingAs($medico)->get(route('studies.interpretations.pdf', $study->id))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $log = AuditLog::where('action', 'INTERPRETATION_PDF_VIEW')->where('study_id', $study->id)->latest('id')->first();
        $this->assertCount(2, $log->new_values['interpretation_ids']);
    }

    public function test_el_pdf_combinado_solo_lleva_lo_que_el_usuario_puede_ver(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $tecnico = $this->user(UserRole::TECNICO); // ve interpretaciones aprobadas, no borradores
        [$torax, $abdomen] = [$this->service('Tórax simple'), $this->service('Abdomen superior')];
        $study = $this->study([$torax, $abdomen], $medico);
        $this->saveReport($medico, $study, $torax, 'Tórax normal.');
        $this->saveReport($medico, $study, $abdomen, 'Abdomen normal.');

        $this->actingAs($tecnico)->get(route('studies.interpretations.pdf', $study->id))->assertNotFound();

        $this->approveReport($medico, $this->current($study, $torax));
        $this->actingAs($tecnico)->get(route('studies.interpretations.pdf', $study->id))->assertOk();
        $log = AuditLog::where('action', 'INTERPRETATION_PDF_VIEW')->where('user_id', $tecnico->id)->latest('id')->first();
        $this->assertSame([$this->current($study, $torax)->id], $log->new_values['interpretation_ids']);
    }

    public function test_correo_y_portal_entregan_todos_los_reportes_aprobados(): void
    {
        Mail::fake();
        $medico = $this->user(UserRole::MEDICO);
        [$torax, $abdomen] = [$this->service('Tórax simple'), $this->service('Abdomen superior')];
        $study = $this->study([$torax, $abdomen], $medico);
        $this->saveReport($medico, $study, $torax, 'Tórax normal.');
        $this->saveReport($medico, $study, $abdomen, 'Abdomen normal.');
        $this->approveReport($medico, $this->current($study, $torax));
        $this->approveReport($medico, $this->current($study, $abdomen));

        $this->actingAs($medico)->post(route('interpretations.email', $this->current($study, $torax)->id))
            ->assertSessionHas('success');
        Mail::assertSent(InterpretationResultMail::class, function (InterpretationResultMail $mail) {
            $this->assertCount(1, $mail->attachments());

            return $mail->envelope()->subject === 'Resultados de su Tórax simple y Abdomen superior · '.brand('clinic_name');
        });

        $this->withSession(['patient_auth_id' => $study->patient_id])->get(route('results.pdf', ['studyId' => $study->id, 'descargar' => 1]))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $log = AuditLog::where('action', 'RESULT_PDF_DOWNLOAD')->where('study_id', $study->id)->latest('id')->first();
        $this->assertEqualsCanonicalizing(
            [$this->current($study, $torax)->id, $this->current($study, $abdomen)->id],
            $log->new_values['interpretation_ids'],
        );
    }
}

<?php

namespace Tests\Feature;

use App\Enums\BiopsyStage;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\BiopsyProcedure;
use App\Models\BiopsySpecimen;
use App\Models\ConsentForm;
use App\Models\PathologyShipment;
use App\Models\RoleViewSetting;
use App\Models\Study;
use App\Models\SurgicalChecklist;
use App\Models\User;
use App\Models\UserViewOverride;
use App\Services\BiopsySafetyBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsBiopsyCases;
use Tests\Feature\Concerns\OpensResultPortal;
use Tests\TestCase;

/**
 * Biopsias, fase 2:
 *  - El estado del ESTUDIO (lista de trabajo) sigue la etapa del caso, solo por las transiciones
 *    de StudyStatus: pausa/toma → En proceso; en patología sigue En proceso; correlación firmada
 *    → Aprobado («Para entrega»), y recepción lo entrega sin que se atore por no ser interpretable.
 *  - Anular una muestra: motivo obligatorio, quién y cuándo, audit_log; nunca se borra; deja de
 *    contar para el envío, la etapa y el tablero; la etiqueta y la hoja de envío lo indican.
 *  - «Solo mis asignados» para el radiólogo, con el criterio de interpretaciones.
 *
 * @see App\Services\BiopsyStudySync
 * @see App\Enums\StudyStatus::transitions()
 */
class BiopsyWorkflowTest extends TestCase
{
    use BuildsBiopsyCases;
    use OpensResultPortal;
    use RefreshDatabase;

    private function statusOf(Study $study): StudyStatus
    {
        return $study->fresh()->status;
    }

    // ── 1. Estado del estudio sincronizado con la etapa ──────────────────────

    public function test_la_maquina_de_estados_del_enum_codifica_las_transiciones_acordadas(): void
    {
        $this->assertTrue(StudyStatus::AGENDADO->canTransitionTo(StudyStatus::EN_PROCESO));
        $this->assertTrue(StudyStatus::EN_ESPERA->canTransitionTo(StudyStatus::EN_PROCESO), 'EN_ESPERA heredado sale a EN_PROCESO.');
        $this->assertTrue(StudyStatus::EN_PROCESO->canTransitionTo(StudyStatus::APROBADO));
        $this->assertTrue(StudyStatus::EN_REVISION->canTransitionTo(StudyStatus::APROBADO));
        $this->assertTrue(StudyStatus::APROBADO->canTransitionTo(StudyStatus::RETRASO));
        $this->assertTrue(StudyStatus::APROBADO->canTransitionTo(StudyStatus::ENTREGADO));
        $this->assertTrue(StudyStatus::RETRASO->canTransitionTo(StudyStatus::ENTREGADO));
        $this->assertTrue(StudyStatus::EN_PROCESO->canTransitionTo(StudyStatus::CANCELADO));

        $this->assertFalse(StudyStatus::APROBADO->canTransitionTo(StudyStatus::EN_PROCESO), 'No se regresa de aprobado.');
        $this->assertFalse(StudyStatus::ENTREGADO->canTransitionTo(StudyStatus::APROBADO), 'Lo entregado no vuelve a «Para entrega».');
        $this->assertFalse(StudyStatus::ENTREGADO->canTransitionTo(StudyStatus::CANCELADO));
        $this->assertFalse(StudyStatus::EN_PROCESO->canTransitionTo(StudyStatus::EN_ESPERA), 'EN_ESPERA salió del flujo (2026-06-24).');
        $this->assertSame([], StudyStatus::CANCELADO->transitions());
    }

    public function test_la_pausa_completa_pasa_el_estudio_de_agendado_a_en_proceso(): void
    {
        $study = $this->biopsyStudy();
        $study->update(['status' => StudyStatus::AGENDADO]);
        $medico = $this->user(UserRole::MEDICO);

        // Preprocedimiento, consentimiento y pausa incompleta: el estudio no se mueve.
        $this->actingAs($medico)->put(route('biopsias.preprocedure', $study->id), $this->preprocedure());
        $this->actingAs($medico)->post(route('biopsias.consent.store', $study->id));
        $consent = ConsentForm::where('study_id', $study->id)->firstOrFail();
        $this->actingAs($medico)->post(route('biopsias.consent.sign', [$study->id, $consent->id]));
        $items = array_fill_keys(array_keys(SurgicalChecklist::BIOPSY_TIME_OUT), true);
        $this->actingAs($medico)->put(route('biopsias.pause', $study->id), ['items' => [...$items, 'alergias' => false]]);
        $this->assertSame(StudyStatus::AGENDADO, $this->statusOf($study));

        // Pausa completa → En proceso, con rastro en audit_log.
        $this->actingAs($medico)->put(route('biopsias.pause', $study->id), ['items' => $items])->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::EN_PROCESO, $this->statusOf($study));

        $log = AuditLog::where('study_id', $study->id)->where('action', 'STUDY_STATUS_SYNC')->firstOrFail();
        $this->assertSame(['status' => StudyStatus::AGENDADO->value], $log->old_values);
        $this->assertSame(['status' => StudyStatus::EN_PROCESO->value], $log->new_values);
    }

    public function test_en_patologia_sigue_en_proceso_y_la_correlacion_lo_deja_para_entrega_sin_atorarse(): void
    {
        $study = $this->biopsyStudy();
        $medico = $this->user(UserRole::MEDICO);
        $recepcion = $this->user(UserRole::RECEPCION);
        $this->assertFalse($study->studyTypes()->first()->is_interpretable, 'Precondición: el tipo de biopsia no es interpretable.');

        $p = $this->withResult($study, $medico);
        $this->assertSame(BiopsyStage::POR_CORRELACIONAR, $p->stage());
        $this->assertSame(StudyStatus::EN_PROCESO, $this->statusOf($study), 'Toma, envío y resultado: En proceso.');
        // El entregable exige la nota del procedimiento finalizada.
        $this->actingAs($medico)->put(route('biopsias.note', $study->id), [...$this->noteFields(), 'finalize' => true])->assertSessionHasNoErrors();

        // Correlación firmada → Aprobado = «Para entrega».
        $this->actingAs($medico)->post(route('biopsias.correlation', $study->id), [
            'concordance' => 'concordante', 'recommendation' => 'alta',
        ])->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::APROBADO, $this->statusOf($study));

        // Recepción lo entrega desde la lista de trabajo: no se atora por no tener interpretación.
        $this->actingAs($recepcion)->post(route('studies.deliver', $study->id), ['delivered_to' => 'El paciente'])
            ->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::ENTREGADO, $this->statusOf($study));

        // Una correlación corregida después de entregar NO regresa el estudio (ENTREGADO no tiene transición).
        $this->actingAs($medico)->post(route('biopsias.correlation', $study->id), [
            'concordance' => 'concordante', 'recommendation' => 'seguimiento_6m',
        ])->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::ENTREGADO, $this->statusOf($study));
    }

    public function test_un_estudio_cancelado_no_cambia_de_estado(): void
    {
        $study = $this->biopsyStudy();
        $medico = $this->user(UserRole::MEDICO);
        $this->actingAs($medico)->put(route('biopsias.preprocedure', $study->id), $this->preprocedure());
        $study->update(['status' => StudyStatus::CANCELADO]);

        $p = BiopsyProcedure::where('study_id', $study->id)->firstOrFail();
        $this->assertNull(app(\App\Services\BiopsyStudySync::class)->sync($p));
        $this->assertSame(StudyStatus::CANCELADO, $this->statusOf($study));
    }

    // ── 2. Anular una muestra registrada por error ───────────────────────────

    public function test_anular_una_muestra_exige_motivo_la_conserva_y_queda_en_bitacora(): void
    {
        $study = $this->biopsyStudy();
        $medico = $this->user(UserRole::MEDICO);
        $this->readyForSampling($study, $medico);
        $this->actingAs($medico)->post(route('biopsias.specimens.store', $study->id), ['fixative' => 'formol_10', 'site' => 'Nódulo']);
        $specimen = BiopsySpecimen::firstOrFail();
        $url = route('biopsias.specimens.void', [$study->id, $specimen->id]);

        $this->actingAs($medico)->post($url, [])->assertSessionHasErrors('reason');
        $this->actingAs($medico)->post($url, ['reason' => 'mal'])->assertSessionHasErrors('reason');
        $this->assertNull($specimen->fresh()->voided_at);

        // Recepción no anula muestras: es un registro clínico del radiólogo.
        $this->actingAs($this->user(UserRole::RECEPCION))->post($url, ['reason' => 'Rotulada con el sitio equivocado'])->assertForbidden();

        $this->actingAs($medico)->post($url, ['reason' => 'Rotulada con el sitio equivocado'])->assertSessionHasNoErrors();
        $specimen->refresh();
        $this->assertNotNull($specimen->voided_at);
        $this->assertSame($medico->id, (int) $specimen->voided_by);
        $this->assertSame('Rotulada con el sitio equivocado', $specimen->void_reason);
        $this->assertSame(1, BiopsySpecimen::count(), 'La muestra anulada no se borra.');

        $log = AuditLog::where('action', 'BIOPSY_SPECIMEN_VOID')->firstOrFail();
        $this->assertSame($medico->id, (int) $log->user_id);
        $this->assertSame($specimen->id, (int) $log->model_id);
        $this->assertStringContainsString('Rotulada con el sitio equivocado', $log->description);
        $this->assertSame('Rotulada con el sitio equivocado', $log->new_values['void_reason']);

        // No se anula dos veces, y el código no se reutiliza en la siguiente muestra.
        $this->actingAs($medico)->post($url, ['reason' => 'Otra vez por error'])->assertSessionHasErrors('error');
        $this->actingAs($medico)->post(route('biopsias.specimens.store', $study->id), ['fixative' => 'formol_10', 'site' => 'Nódulo']);
        $this->assertSame(BiopsyProcedure::firstOrFail()->folio.'-2', BiopsySpecimen::latest('id')->first()->code);
    }

    public function test_una_muestra_anulada_no_se_envia_ni_cuenta_para_la_etapa_ni_el_tablero(): void
    {
        $study = $this->biopsyStudy();
        $medico = $this->user(UserRole::MEDICO);
        $p = $this->readyForSampling($study, $medico);
        $this->actingAs($medico)->post(route('biopsias.specimens.store', $study->id), ['fixative' => 'formol_10', 'site' => 'Lesión A']);
        $this->actingAs($medico)->post(route('biopsias.specimens.store', $study->id), ['fixative' => 'formol_10', 'site' => 'Lesión B']);
        [$a, $b] = BiopsySpecimen::orderBy('sequence')->get()->all();

        $this->actingAs($medico)->post(route('biopsias.specimens.void', [$study->id, $a->id]), ['reason' => 'Frasco sin rotular a tiempo']);

        // El envío solo lleva la muestra vigente.
        $this->actingAs($medico)->post(route('biopsias.shipments.store', $study->id), ['pathology_lab_id' => $this->lab->id])->assertSessionHasNoErrors();
        $this->assertNull($a->fresh()->pathology_shipment_id, 'La anulada no viaja a patología.');
        $this->assertNotNull($b->fresh()->pathology_shipment_id);
        $this->assertSame(BiopsyStage::EN_PATOLOGIA, $p->fresh()->stage(), 'La anulada sin enviar no deja el caso «por enviar».');

        // Si se anulan todas, el caso vuelve a la toma de muestra.
        $this->actingAs($medico)->post(route('biopsias.specimens.void', [$study->id, $b->id]), ['reason' => 'Muestra contaminada en el traslado']);
        $this->assertSame(BiopsyStage::TOMA, $p->fresh()->stage());

        // Y un envío vencido cuyas muestras están todas anuladas no es un «resultado perdido».
        PathologyShipment::query()->update(['sent_at' => now()->subDays(20)]);
        $this->assertSame(0, app(BiopsySafetyBoard::class)->build(null, 10)['indicators']['lost_results']['count']);
        $this->assertSame([], BiopsySafetyBoard::alertsFor($p->fresh(), 10));
    }

    public function test_la_etiqueta_y_la_hoja_de_envio_indican_la_muestra_anulada(): void
    {
        $study = $this->biopsyStudy();
        $medico = $this->user(UserRole::MEDICO);
        $p = $this->readyForSampling($study, $medico);
        $this->actingAs($medico)->post(route('biopsias.specimens.store', $study->id), ['fixative' => 'formol_10', 'site' => 'Lesión']);
        $this->actingAs($medico)->post(route('biopsias.shipments.store', $study->id), ['pathology_lab_id' => $this->lab->id]);
        $specimen = BiopsySpecimen::firstOrFail();
        $this->actingAs($medico)->post(route('biopsias.specimens.void', [$study->id, $specimen->id]), ['reason' => 'Lateralidad mal rotulada']);
        $specimen->refresh();
        $shipment = PathologyShipment::with(['lab', 'sender', 'specimens'])->firstOrFail();
        $study->load(['patient', 'doctor', 'studyTypes', 'branch']);

        // Las vistas de los impresos (lo que dompdf rasteriza) llevan el sello y el motivo.
        $labels = view('pdf.biopsy-labels', [
            'patient' => $study->patient, 'procedure' => $p,
            'labels' => collect([['specimen' => $specimen, 'qr' => 'data:image/svg+xml;base64,']]),
        ])->render();
        $this->assertStringContainsString('ANULADA', $labels);
        $this->assertStringContainsString('Lateralidad mal rotulada', $labels);

        $sheet = view('pdf.pathology-shipment', [
            'study' => $study, 'patient' => $study->patient, 'procedure' => $p, 'shipment' => $shipment, 'qr' => 'data:image/svg+xml;base64,',
        ])->render();
        $this->assertStringContainsString('ANULADA', $sheet);
        $this->assertStringContainsString('Lateralidad mal rotulada', $sheet);
        $this->assertStringContainsString('1 anulada(s)', $sheet);

        // Y los PDF se siguen generando.
        $this->actingAs($medico)->get(route('biopsias.labels.pdf', $study->id))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs($medico)->get(route('biopsias.shipments.pdf', $shipment->id))->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    // ── 3. «Solo mis asignados» para el radiólogo ────────────────────────────

    private function folioRows(User $user): array
    {
        $rows = [];
        $this->actingAs($user)->get(route('biopsias.index', ['etapa' => 'todas']))->assertOk()
            ->assertInertia(function (Assert $page) use (&$rows) {
                $rows = collect($page->toArray()['props']['rows'])->pluck('study_id')->sort()->values()->all();
            });

        return $rows;
    }

    public function test_el_radiologo_solo_ve_sus_casos_asignados_salvo_que_vea_todos(): void
    {
        // Desde la paridad con el sistema anterior (2026-10-24) el radiólogo ve todos por línea base;
        // una plantilla del rol que apague «Ver todos los procedimientos» lo deja en «solo mis asignados».
        RoleViewSetting::create(['role' => UserRole::MEDICO->value, 'view_key' => 'scope.todos_estudios', 'capability' => 'ver', 'enabled' => false]);
        $medicoA = $this->user(UserRole::MEDICO);
        $medicoB = $this->user(UserRole::MEDICO);
        $suyo = $this->biopsyStudy();
        $suyo->update(['radiologist_id' => $medicoA->id]);
        $ajeno = $this->biopsyStudy();
        $ajeno->update(['radiologist_id' => $medicoB->id]);
        $sinAsignar = $this->biopsyStudy();
        $todos = [$suyo->id, $ajeno->id, $sinAsignar->id];

        $this->assertSame([$suyo->id], $this->folioRows($medicoA));
        $this->actingAs($medicoA)->get(route('biopsias.index'))
            ->assertInertia(fn (Assert $page) => $page->where('filters.only_mine', true));

        // Maestro (scope.todos_estudios por línea base), admin y recepción ven todos.
        $this->assertSame($todos, $this->folioRows($this->user(UserRole::RADIOLOGO_MAESTRO)));
        $this->assertSame($todos, $this->folioRows($this->user(UserRole::ADMIN)));
        $this->assertSame($todos, $this->folioRows($this->user(UserRole::RECEPCION)));

        // Con el permiso «Ver todos los procedimientos» encendido para él, el radiólogo ve todos.
        UserViewOverride::create(['user_id' => $medicoA->id, 'view_key' => 'scope.todos_estudios', 'capability' => 'ver', 'enabled' => true]);
        $this->assertSame($todos, $this->folioRows($medicoA));
        $this->actingAs($medicoA)->get(route('biopsias.index'))
            ->assertInertia(fn (Assert $page) => $page->where('filters.only_mine', false));
    }

    // ── 4. Entrega del resultado de biopsia (correo, WhatsApp, portal) y retraso ──

    /** Caso con nota (finalizada o no), resultado y correlación firmada: el estudio queda Aprobado. */
    private function signedCase(Study $study, User $medico, bool $finalizeNote = true): BiopsyProcedure
    {
        $this->readyForSampling($study, $medico);
        $this->actingAs($medico)->put(route('biopsias.note', $study->id), [...$this->noteFields(), 'finalize' => $finalizeNote])->assertSessionHasNoErrors();
        $this->actingAs($medico)->post(route('biopsias.specimens.store', $study->id), ['fixative' => 'formol_10', 'site' => 'Nódulo']);
        $this->actingAs($medico)->post(route('biopsias.shipments.store', $study->id), ['pathology_lab_id' => $this->lab->id]);
        $this->actingAs($medico)->post(route('biopsias.result.store', $study->id), [
            'diagnosis' => 'Nódulo folicular benigno.', 'category' => 'benigno', 'pathologist_name' => 'Patólogo de prueba',
            'reported_on' => now()->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->actingAs($medico)->post(route('biopsias.correlation', $study->id), [
            'concordance' => 'concordante', 'recommendation' => 'seguimiento_6m', 'final_category' => 'TR3',
        ])->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::APROBADO, $this->statusOf($study));

        return BiopsyProcedure::where('study_id', $study->id)->firstOrFail();
    }

    public function test_la_entrega_por_correo_envia_el_resultado_de_biopsia_con_el_enlace_al_portal(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $study = $this->biopsyStudy();
        $study->patient->update(['email' => 'paciente@ejemplo.test']);
        $this->signedCase($study, $this->user(UserRole::MEDICO));

        $this->actingAs($this->user(UserRole::RECEPCION))->post(route('studies.deliver', $study->id), [
            'delivered_to' => 'Correo del paciente', 'channel' => 'email',
        ])->assertSessionHasNoErrors();

        $this->assertSame(StudyStatus::ENTREGADO, $this->statusOf($study));
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\BiopsyResultMail::class, fn ($m) => $m->hasTo('paciente@ejemplo.test')
            && $m->study->is($study) && str_contains($m->portalUrl, '/resultados/ver/'));
        \Illuminate\Support\Facades\Mail::assertNotSent(\App\Mail\InterpretationResultMail::class);

        // El adjunto es el PDF del resultado (nota + resultado + correlación) con la marca.
        $mail = \Illuminate\Support\Facades\Mail::sent(\App\Mail\BiopsyResultMail::class)->first();
        $attachments = $mail->attachments();
        $this->assertCount(1, $attachments);
        $this->assertStringContainsString('biopsia.pdf', $attachments[0]->as);
        $html = view('pdf.biopsy-note', app(\App\Services\BiopsyResultPdfService::class)
            ->viewData($study->fresh(), app(\App\Services\BiopsyResultPdfService::class)->finalizedNote($study), 'Resultado de biopsia'))->render();
        foreach (['Resultado de biopsia', 'Resultado histopatológico', 'Nódulo folicular benigno.', 'Correlación radio-patológica', 'Concordante'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_sin_nota_finalizada_no_hay_resultado_de_biopsia_que_entregar(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $study = $this->biopsyStudy();
        $study->patient->update(['email' => 'paciente@ejemplo.test']);
        $this->signedCase($study, $this->user(UserRole::MEDICO), finalizeNote: false);

        // Misma condición en todos los canales: tampoco se entrega en persona con la nota en borrador.
        $recepcion = $this->user(UserRole::RECEPCION);
        foreach ([['channel' => 'email'], []] as $channel) {
            $this->actingAs($recepcion)->post(route('studies.deliver', $study->id), ['delivered_to' => 'El paciente', ...$channel])
                ->assertSessionHasErrors(['error' => 'La nota del procedimiento aún no está finalizada: no se puede entregar el resultado de la biopsia.']);
        }

        \Illuminate\Support\Facades\Mail::assertNothingSent();
        $this->assertSame(StudyStatus::APROBADO, $this->statusOf($study));
    }

    public function test_whatsapp_y_los_dos_portales_entregan_el_resultado_de_biopsia(): void
    {
        $study = $this->biopsyStudy();
        $this->signedCase($study, $this->user(UserRole::MEDICO));

        // WhatsApp: el enlace tokenizado del portal también existe para la biopsia.
        $this->actingAs($this->user(UserRole::RECEPCION))->getJson(route('studies.result-link', $study->id))
            ->assertOk()->assertJsonPath('url', fn ($url) => str_contains($url, '/resultados/ver/'));
        auth()->logout();

        // Portal por enlace (sesión de paciente tras el 2º factor, acotada al estudio): resultado y PDF.
        $portal = $this->portalSessionFor($study);
        $this->withSession($portal)->get(route('results.dashboard'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('study.id', $study->id)->where('study.has_biopsy_result', true));
        $this->withSession($portal)->get(route('results.pdf', $study->id))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertDatabaseHas('audit_log', ['action' => 'RESULT_PDF_VIEW', 'study_id' => $study->id]);

        // Portal con cuenta del paciente.
        $account = \App\Models\PatientUser::create(['name' => 'Paciente de prueba']);
        \App\Models\PatientUserLink::create(['patient_user_id' => $account->id, 'patient_id' => $study->patient_id,
            'relationship' => 'self', 'consent_at' => now()]);
        $this->actingAs($account, 'patient')->get(route('portal.home'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('studies.0.has_biopsy_result', true));
    }

    public function test_un_estudio_intervencionista_pasa_a_retraso_contando_desde_la_correlacion(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $viejo = $this->biopsyStudy();
        $p = $this->signedCase($viejo, $medico);
        $reciente = $this->biopsyStudy();
        $this->signedCase($reciente, $medico);

        // La correlación del primero se firmó hace dos semanas (más de 3 días hábiles).
        \App\Models\RadpathCorrelation::where('biopsy_procedure_id', $p->id)->update(['signed_at' => now()->subDays(14)]);

        $this->artisan('studies:flag-overdue')->assertSuccessful();

        $this->assertSame(StudyStatus::RETRASO, $this->statusOf($viejo));
        $this->assertSame(StudyStatus::APROBADO, $this->statusOf($reciente), 'Recién firmada: aún no es retraso.');
    }

    // ── 5. Guardas: entrega con resultado corregido y anulación con resultado vigente ──

    public function test_no_se_entrega_una_biopsia_cuyo_resultado_se_corrigio_despues_de_aprobar(): void
    {
        $study = $this->biopsyStudy();
        $study->patient->update(['email' => 'paciente@ejemplo.test']);
        $medico = $this->user(UserRole::MEDICO);
        $recepcion = $this->user(UserRole::RECEPCION);
        $p = $this->signedCase($study, $medico);

        // Llega una adenda del patólogo: resultado v2. El estudio sigue Aprobado (no hay transición
        // de regreso), pero la etapa vuelve a «por correlacionar».
        $this->actingAs($medico)->post(route('biopsias.result.store', $study->id), [
            'diagnosis' => 'Adenda: carcinoma papilar.', 'category' => 'maligno', 'pathologist_name' => 'Patólogo de prueba',
            'reported_on' => now()->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->assertSame(BiopsyStage::POR_CORRELACIONAR, $p->fresh()->stage());
        $this->assertSame(StudyStatus::APROBADO, $this->statusOf($study));

        // Ningún canal entrega: en persona, correo y WhatsApp.
        \Illuminate\Support\Facades\Mail::fake();
        foreach ([[], ['channel' => 'email'], ['channel' => 'whatsapp']] as $channel) {
            $this->actingAs($recepcion)->post(route('studies.deliver', $study->id), ['delivered_to' => 'El paciente', ...$channel])
                ->assertSessionHasErrors(['error' => 'El resultado de patología cambió: falta firmar la correlación nueva antes de entregar.']);
        }
        $this->actingAs($recepcion)->getJson(route('studies.result-link', $study->id))->assertStatus(422);
        \Illuminate\Support\Facades\Mail::assertNothingSent();
        $this->assertSame(StudyStatus::APROBADO, $this->statusOf($study));

        // Firmada de nuevo la correlación sobre el resultado vigente, se entrega.
        $this->actingAs($medico)->post(route('biopsias.correlation', $study->id), [
            'concordance' => 'concordante', 'recommendation' => 'cirugia',
        ])->assertSessionHasNoErrors();
        $this->actingAs($recepcion)->post(route('studies.deliver', $study->id), ['delivered_to' => 'El paciente'])->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::ENTREGADO, $this->statusOf($study));
    }

    public function test_los_estudios_que_no_son_biopsia_se_entregan_como_siempre(): void
    {
        $study = $this->biopsyStudy(interventional: false);
        $study->update(['status' => StudyStatus::APROBADO]);

        $this->assertNull(app(\App\Services\BiopsyResultPdfService::class)->deliveryBlockReason($study));
        $this->actingAs($this->user(UserRole::RECEPCION))->post(route('studies.deliver', $study->id), ['delivered_to' => 'El paciente'])
            ->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::ENTREGADO, $this->statusOf($study));
    }

    public function test_una_muestra_con_resultado_vigente_ya_no_se_anula(): void
    {
        $study = $this->biopsyStudy();
        $medico = $this->user(UserRole::MEDICO);
        $this->withResult($study, $medico);
        $enviada = BiopsySpecimen::firstOrFail();
        $url = route('biopsias.specimens.void', [$study->id, $enviada->id]);

        // JSON: 422 con el mensaje. Inertia/formulario: regresa con el error.
        $this->actingAs($medico)->postJson($url, ['reason' => 'Rotulada con el sitio equivocado'])
            ->assertStatus(422)
            ->assertJsonPath('errors.error.0', fn ($msg) => str_contains($msg, 'ya tiene un resultado de patología vigente'));
        $this->actingAs($medico)->post($url, ['reason' => 'Rotulada con el sitio equivocado'])->assertSessionHasErrors('error');
        $this->assertNull($enviada->fresh()->voided_at);
        $this->actingAs($medico)->get(route('biopsias.show', $study->id))
            ->assertInertia(fn (Assert $page) => $page->where('specimens.0.voidable', false));

        // Una muestra tomada después y aún sin envío ni resultado sí se puede anular.
        $this->actingAs($medico)->post(route('biopsias.specimens.store', $study->id), ['fixative' => 'formol_10', 'site' => 'Toma adicional']);
        $nueva = BiopsySpecimen::latest('id')->firstOrFail();
        $this->actingAs($medico)->post(route('biopsias.specimens.void', [$study->id, $nueva->id]), ['reason' => 'Frasco duplicado por error'])
            ->assertSessionHasNoErrors();
        $this->assertNotNull($nueva->fresh()->voided_at);
    }
}

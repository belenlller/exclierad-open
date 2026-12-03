<?php

namespace Tests\Feature;

use App\Enums\BiopsyStage;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\BiopsyProcedure;
use App\Models\BiopsySpecimen;
use App\Models\Branch;
use App\Models\ClinicalNote;
use App\Models\ConsentForm;
use App\Models\DocumentSeal;
use App\Models\Modality;
use App\Models\PathologyLab;
use App\Models\PathologyResult;
use App\Models\PathologyShipment;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\RadpathCorrelation;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\SurgicalChecklist;
use App\Models\User;
use App\Services\DocumentSealService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsBiopsyCases;
use Tests\TestCase;

/**
 * Módulo de BIOPSIAS: las reglas de seguridad clínica que no se pueden romper.
 *
 *  - La pausa de seguridad es BLOQUEANTE: sin ella no existe toma de muestra.
 *  - La nota del procedimiento finalizada es inmutable (NOM-004): guardar de nuevo versiona.
 *  - Una correlación discordante o no diagnóstica sin rebiopsia/revisión se rechaza.
 *  - El tablero cuenta bien los resultados vencidos (muestras «perdidas»).
 *  - Las Gates por rol: el radiólogo realiza y firma; recepción envía; admin ve todo.
 *  - Con `biopsias_enabled = false` el módulo responde 404.
 *
 * @see App\Http\Controllers\BiopsyController
 * @see App\Services\BiopsySafetyBoard
 */
class BiopsyModuleTest extends TestCase
{
    use BuildsBiopsyCases;
    use RefreshDatabase;

    // ── 1. Pausa de seguridad bloqueante ─────────────────────────────────────

    public function test_sin_pausa_de_seguridad_no_se_registra_la_muestra(): void
    {
        $study = $this->biopsyStudy();
        $medico = $this->user(UserRole::MEDICO);
        $specimen = ['fixative' => 'formol_10', 'site' => 'Nódulo', 'cores' => 2];

        // Sin caso abierto ni pausa: rechazada.
        $this->actingAs($medico)->post(route('biopsias.specimens.store', $study->id), $specimen)->assertSessionHasErrors('error');

        // Preprocedimiento y consentimiento firmado, pero la pausa INCOMPLETA (falta un punto).
        $this->actingAs($medico)->put(route('biopsias.preprocedure', $study->id), $this->preprocedure())->assertSessionHasNoErrors();
        $this->actingAs($medico)->post(route('biopsias.consent.store', $study->id));
        $consent = ConsentForm::where('study_id', $study->id)->firstOrFail();
        $this->actingAs($medico)->post(route('biopsias.consent.sign', [$study->id, $consent->id]));
        $items = array_fill_keys(array_keys(SurgicalChecklist::BIOPSY_TIME_OUT), true);
        $items['anticoagulacion'] = false;
        $this->actingAs($medico)->put(route('biopsias.pause', $study->id), ['items' => $items])->assertSessionHasNoErrors();

        $this->actingAs($medico)->post(route('biopsias.specimens.store', $study->id), $specimen)->assertSessionHasErrors('error');
        $this->assertSame(0, BiopsySpecimen::count(), 'Sin pausa completa no debe existir ninguna muestra.');

        // Con la pausa completa, la toma se registra con su código único y el operador queda fijado.
        $this->actingAs($medico)->put(route('biopsias.pause', $study->id), ['items' => [...$items, 'anticoagulacion' => true]])->assertSessionHasNoErrors();
        $this->actingAs($medico)->post(route('biopsias.specimens.store', $study->id), $specimen)->assertSessionHasNoErrors();

        $p = BiopsyProcedure::where('study_id', $study->id)->firstOrFail();
        $this->assertSame(1, BiopsySpecimen::count());
        $this->assertSame($p->folio.'-1', BiopsySpecimen::first()->code);
        $this->assertMatchesRegularExpression('/^BX-\d{4}-\d{4}$/', $p->folio);
        $this->assertSame($medico->id, (int) $p->performed_by);
        $this->assertSame(BiopsyStage::POR_ENVIAR, $p->fresh()->stage());

        // La pausa confirmada es inmutable.
        $this->actingAs($medico)->put(route('biopsias.pause', $study->id), ['items' => ['identidad' => false]])->assertSessionHasErrors('error');
    }

    public function test_la_pausa_no_confirma_un_consentimiento_que_no_esta_firmado(): void
    {
        $study = $this->biopsyStudy();
        $medico = $this->user(UserRole::MEDICO);
        $this->actingAs($medico)->put(route('biopsias.preprocedure', $study->id), $this->preprocedure());

        $this->actingAs($medico)->put(route('biopsias.pause', $study->id), [
            'items' => array_fill_keys(array_keys(SurgicalChecklist::BIOPSY_TIME_OUT), true),
        ])->assertSessionHasErrors('items.consentimiento');

        $this->assertFalse(BiopsyProcedure::where('study_id', $study->id)->first()->pauseComplete());
    }

    // ── 2. Nota NOM-004: finalizada = inmutable, se versiona ─────────────────

    public function test_una_nota_finalizada_no_se_edita_se_versiona(): void
    {
        $study = $this->biopsyStudy();
        $medico = $this->user(UserRole::MEDICO);
        $this->readyForSampling($study, $medico);

        $this->actingAs($medico)->put(route('biopsias.note', $study->id), [...$this->noteFields(), 'finalize' => true])->assertSessionHasNoErrors();
        $v1 = ClinicalNote::where('study_id', $study->id)->where('type', BiopsyProcedure::NOTE_TYPE)->firstOrFail();
        $this->assertNotNull($v1->finalized_at);
        $this->assertSame($medico->id, (int) $v1->approved_by);
        $this->assertStringContainsString('Hallazgos: Material adecuado.', $v1->content);
        $this->assertStringContainsString('Guía por imagen: Ultrasonido', $v1->content, 'El motor de notas imprime la etiqueta de la opción.');
        $this->assertDatabaseHas('document_seals', ['sealable_type' => ClinicalNote::class, 'sealable_id' => $v1->id]);
        $originalContent = $v1->content;

        // Corregir la nota finalizada: NO edita en sitio, crea la versión 2.
        $this->actingAs($medico)->put(route('biopsias.note', $study->id), $this->noteFields(['hallazgos' => 'Corrección posterior.']))->assertSessionHasNoErrors();

        $v1->refresh();
        $this->assertSame($originalContent, $v1->content, 'La versión finalizada no se edita.');
        $this->assertNotNull($v1->finalized_at);
        $this->assertNull(DB::table('clinical_notes')->where('id', $v1->id)->value('is_current'), 'La anterior queda is_current = NULL (no false).');

        $v2 = ClinicalNote::where('study_id', $study->id)->where('type', BiopsyProcedure::NOTE_TYPE)->where('is_current', true)->firstOrFail();
        $this->assertSame(2, (int) $v2->version);
        $this->assertSame($v1->note_group, $v2->note_group);
        $this->assertNull($v2->finalized_at, 'La nueva versión nace en borrador.');
        $this->assertStringContainsString('Corrección posterior.', $v2->content);

        // El sello de la v1 sigue verificando: el histórico permanece íntegro.
        $this->assertTrue(app(DocumentSealService::class)->verify($v1, $v1->only([
            'patient_id', 'study_id', 'user_id', 'type', 'content', 'version', 'approved_by',
        ])));
        $this->assertSame(1, DocumentSeal::where('sealable_type', ClinicalNote::class)->count());
    }

    // ── 3. Correlación discordante exige rebiopsia o revisión ───────────────

    public function test_una_correlacion_discordante_sin_recomendacion_de_rebiopsia_se_rechaza(): void
    {
        $study = $this->biopsyStudy();
        $medico = $this->user(UserRole::MEDICO);
        $p = $this->withResult($study, $medico);

        foreach (['alta', 'seguimiento_6m', 'cirugia'] as $recommendation) {
            $this->actingAs($medico)->post(route('biopsias.correlation', $study->id), [
                'concordance' => 'discordante', 'recommendation' => $recommendation,
            ])->assertSessionHasErrors('recommendation');
        }
        $this->assertSame(0, RadpathCorrelation::count(), 'Ninguna correlación discordante sin acción debe guardarse.');

        $this->actingAs($medico)->post(route('biopsias.correlation', $study->id), [
            'concordance' => 'discordante', 'recommendation' => 'rebiopsia', 'final_category' => 'TR4',
        ])->assertSessionHasNoErrors();

        $c = RadpathCorrelation::firstOrFail();
        $this->assertSame('rebiopsia', $c->recommendation);
        $this->assertSame(Carbon::today()->addDays(30)->toDateString(), $c->follow_up_due_on->toDateString(), 'Plazo por defecto de la rebiopsia.');
        $this->assertTrue(app(DocumentSealService::class)->verify($c, $c->fresh()->sealPayload()), 'La correlación firmada queda sellada.');
        $this->assertSame(BiopsyStage::SEGUIMIENTO, $p->fresh()->stage());
    }

    public function test_un_resultado_no_diagnostico_solo_admite_correlacion_no_diagnostica(): void
    {
        $study = $this->biopsyStudy();
        $medico = $this->user(UserRole::MEDICO);
        $this->withResult($study, $medico, 'no_diagnostico');

        $this->actingAs($medico)->post(route('biopsias.correlation', $study->id), [
            'concordance' => 'concordante', 'recommendation' => 'alta',
        ])->assertSessionHasErrors('concordance');
        $this->actingAs($medico)->post(route('biopsias.correlation', $study->id), [
            'concordance' => 'no_diagnostica', 'recommendation' => 'alta',
        ])->assertSessionHasErrors('recommendation');
        $this->actingAs($medico)->post(route('biopsias.correlation', $study->id), [
            'concordance' => 'no_diagnostica', 'recommendation' => 'revision',
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, RadpathCorrelation::count());
    }

    // ── 4. Tablero de seguridad: resultados vencidos ─────────────────────────

    public function test_el_tablero_cuenta_bien_los_resultados_vencidos(): void
    {
        $perdido = $this->shippedCase(15);                       // vencido: cuenta
        $this->shippedCase(5);                                    // dentro del plazo
        $this->shippedCase(20, withResult: true);                 // ya tiene resultado
        $this->shippedCase(30, cancelled: true);                  // estudio cancelado
        $otraUnidad = Branch::create(['name' => 'Otra unidad']);
        $this->shippedCase(25, branch: $otraUnidad);              // vencido en OTRA unidad

        $admin = $this->user(UserRole::ADMIN);
        $this->actingAs($admin)->get(route('biopsias.dashboard', ['dias' => 10]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Biopsias/Dashboard')
                ->where('board.overdue_days', 10)
                ->where('board.indicators.lost_results.count', 2)
                ->where('board.indicators.lost_results.rows.0.days', 25)
                ->where('board.indicators.lost_results.rows.1.folio', $perdido->folio));

        // Con un plazo menor, el envío de hace 5 días también cuenta.
        $this->actingAs($admin)->get(route('biopsias.dashboard', ['dias' => 3]))
            ->assertInertia(fn (Assert $page) => $page->where('board.indicators.lost_results.count', 3));

        // Recepción, casada a su unidad, no ve el caso de la otra unidad.
        $recepcion = $this->user(UserRole::RECEPCION);
        $this->actingAs($recepcion)->get(route('biopsias.dashboard', ['dias' => 10]))
            ->assertInertia(fn (Assert $page) => $page->where('board.indicators.lost_results.count', 1));

        // La alerta también aparece en la lista de trabajo del caso.
        $alerts = \App\Services\BiopsySafetyBoard::alertsFor($perdido->fresh(), 10);
        $this->assertSame('lost', $alerts[0]['key']);
    }

    public function test_el_tablero_cuenta_discordantes_sin_accion_y_seguimientos_vencidos(): void
    {
        $study = $this->biopsyStudy();
        $medico = $this->user(UserRole::MEDICO);
        $p = $this->withResult($study, $medico);
        $this->actingAs($medico)->post(route('biopsias.correlation', $study->id), [
            'concordance' => 'discordante', 'recommendation' => 'rebiopsia', 'follow_up_due_on' => now()->toDateString(),
        ])->assertSessionHasNoErrors();

        $board = app(\App\Services\BiopsySafetyBoard::class);
        $this->assertSame(1, $board->build(null, 10)['indicators']['discordant_no_action']['count']);
        $this->assertSame(0, $board->build(null, 10)['indicators']['overdue_followups']['count'], 'Vence hoy: aún no está vencido.');
        $this->assertSame(1, $board->build(null, 10, now()->addDays(2))['indicators']['overdue_followups']['count']);

        // Cumplir la recomendación saca el caso de ambos indicadores; notificar lo cierra.
        $this->actingAs($medico)->post(route('biopsias.recommendation', $study->id), ['note' => 'Rebiopsia agendada'])->assertSessionHasNoErrors();
        $this->actingAs($medico)->post(route('biopsias.notify', $study->id), ['channel' => 'telefono'])->assertSessionHasNoErrors();
        $built = $board->build(null, 10, now()->addDays(2));
        $this->assertSame(0, $built['indicators']['discordant_no_action']['count']);
        $this->assertSame(0, $built['indicators']['overdue_followups']['count']);
        $this->assertSame(BiopsyStage::CERRADA, $p->fresh()->stage());
    }

    // ── 5. Gates por rol ─────────────────────────────────────────────────────

    public function test_las_gates_por_rol_funcionan(): void
    {
        $matrix = [
            // rol => [ver, realizar, registrar envío]
            [UserRole::ADMIN, true, true, true],
            [UserRole::MEDICO, true, true, true],
            [UserRole::RADIOLOGO_MAESTRO, true, true, true],
            [UserRole::RECEPCION, true, false, true],
            [UserRole::TECNICO, true, false, true],
            [UserRole::ADMINISTRATIVO, true, false, true],
            [UserRole::RADIOLOGO_RESIDENTE, false, false, false],
            [UserRole::DEPENDENCIA, false, false, false],
        ];
        foreach ($matrix as [$role, $ver, $realizar, $registrar]) {
            $u = $this->user($role);
            $this->assertSame($ver, Gate::forUser($u)->allows('ver-biopsias'), "ver-biopsias · {$role->name}");
            $this->assertSame($realizar, Gate::forUser($u)->allows('realizar-biopsia'), "realizar-biopsia · {$role->name}");
            $this->assertSame($registrar, Gate::forUser($u)->allows('registrar-envio-patologia'), "registrar-envio-patologia · {$role->name}");
        }

        $study = $this->biopsyStudy();
        $recepcion = $this->user(UserRole::RECEPCION);
        $medico = $this->user(UserRole::MEDICO);

        // Recepción ve el módulo pero no realiza ni firma.
        $this->actingAs($recepcion)->get(route('biopsias.index'))->assertOk();
        $this->actingAs($recepcion)->get(route('biopsias.show', $study->id))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Biopsias/Show')
                ->where('permissions.realizar', false)->where('permissions.registrar', true));
        $this->actingAs($recepcion)->put(route('biopsias.preprocedure', $study->id), $this->preprocedure())->assertForbidden();

        // El radiólogo prepara y toma la muestra; recepción registra el envío.
        $this->readyForSampling($study, $medico);
        $this->actingAs($recepcion)->post(route('biopsias.specimens.store', $study->id), ['fixative' => 'alcohol', 'site' => 'Nódulo'])->assertForbidden();
        $this->actingAs($medico)->post(route('biopsias.specimens.store', $study->id), ['fixative' => 'alcohol', 'site' => 'Nódulo'])->assertSessionHasNoErrors();
        $this->actingAs($recepcion)->post(route('biopsias.shipments.store', $study->id), ['pathology_lab_id' => $this->lab->id])->assertSessionHasNoErrors();
        $this->assertSame(1, PathologyShipment::count());
        $this->actingAs($recepcion)->post(route('biopsias.correlation', $study->id), ['concordance' => 'concordante', 'recommendation' => 'alta'])->assertForbidden();

        // Residente y dependencia no entran.
        $this->actingAs($this->user(UserRole::RADIOLOGO_RESIDENTE))->get(route('biopsias.index'))->assertForbidden();
        $this->actingAs($this->user(UserRole::DEPENDENCIA))->get(route('biopsias.index'))->assertForbidden();

        // Un estudio de otra unidad no existe para quien está casado a la suya.
        $ajeno = $this->biopsyStudy(Branch::create(['name' => 'Otra unidad']));
        $this->actingAs($recepcion)->get(route('biopsias.show', $ajeno->id))->assertNotFound();
        // Admin ve todo, incluida la otra unidad.
        $this->actingAs($this->user(UserRole::ADMIN))->get(route('biopsias.show', $ajeno->id))->assertOk();
    }

    public function test_un_estudio_que_no_es_intervencionista_no_abre_caso(): void
    {
        $study = $this->biopsyStudy(interventional: false);
        $this->actingAs($this->user(UserRole::ADMIN))->get(route('biopsias.show', $study->id))->assertNotFound();
    }

    // ── 6. Bandera del módulo ────────────────────────────────────────────────

    public function test_con_la_bandera_apagada_las_rutas_dan_404(): void
    {
        $study = $this->biopsyStudy();
        $admin = $this->user(UserRole::ADMIN);

        // Por defecto (sin ajuste) el módulo está encendido y en el menú.
        $this->actingAs($admin)->get(route('biopsias.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('auth.views', fn ($views) => ($views['menu.biopsias'] ?? null) === true));

        Setting::set('biopsias_enabled', false);

        $this->actingAs($admin)->get(route('biopsias.index'))->assertNotFound();
        $this->actingAs($admin)->get(route('biopsias.dashboard'))->assertNotFound();
        $this->actingAs($admin)->get(route('biopsias.show', $study->id))->assertNotFound();
        $this->actingAs($admin)->put(route('biopsias.preprocedure', $study->id), $this->preprocedure())->assertNotFound();
        $this->actingAs($admin)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('auth.views', fn ($views) => ($views['menu.biopsias'] ?? null) === false));
    }

    // ── Datos demo ───────────────────────────────────────────────────────────

    public function test_el_seeder_demo_siembra_casos_en_distintas_etapas_y_es_idempotente(): void
    {
        $this->seed(\Database\Seeders\DemoCatalogSeeder::class);
        $this->seed(\Database\Seeders\DemoUsersSeeder::class);
        $this->seed(\Database\Seeders\BiopsyDemoSeeder::class);

        $stages = Study::interventional()->with('biopsyProcedure')->get()
            ->map(fn (Study $s) => BiopsyProcedure::stageForStudy($s)->value)->countBy()->all();
        foreach (['agendada', 'preprocedimiento', 'en_patologia', 'por_correlacionar', 'seguimiento', 'cerrada'] as $stage) {
            $this->assertArrayHasKey($stage, $stages, "Falta un caso demo en la etapa «{$stage}».");
        }
        $this->assertSame(8, array_sum($stages));

        $board = app(\App\Services\BiopsySafetyBoard::class)->build(null, 10)['indicators'];
        $this->assertSame(1, $board['lost_results']['count'], 'Una muestra «perdida» de más de 10 días.');
        $this->assertSame(1, $board['discordant_no_action']['count']);
        $this->assertSame(1, $board['overdue_followups']['count']);

        // Al menos un tipo intervencionista por guía (US, mastografía/estereotaxia, TC).
        foreach (['US', 'MG', 'TC'] as $code) {
            $this->assertTrue(StudyType::interventional()->whereHas('modality', fn ($q) => $q->where('code', $code))->exists(), "Sin tipo intervencionista {$code}.");
        }

        // Idempotente: una segunda corrida no duplica nada.
        $this->seed(\Database\Seeders\BiopsyDemoSeeder::class);
        $this->assertSame(7, BiopsyProcedure::count());
        $this->assertSame(8, Study::interventional()->count());
    }

    public function test_el_seeder_demo_no_siembra_con_la_base_en_vivo(): void
    {
        Setting::set(\App\Support\DemoAccess::CLINIC_LIVE, true);
        $this->seed(\Database\Seeders\BiopsyDemoSeeder::class);

        $this->assertSame(0, StudyType::interventional()->count());
        $this->assertSame(1, PathologyLab::count(), 'Solo el laboratorio creado por la prueba.');
    }
}

<?php

namespace Tests\Feature;

use App\Enums\BranchModule;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\DialysisSchedule;
use App\Models\DialysisSession;
use App\Models\DialysisStation;
use App\Models\DocumentSeal;
use App\Models\HemodialysisNote;
use App\Models\Interpretation;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\PriceList;
use App\Models\ResultToken;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use App\Services\SealVerifier;
use App\Support\ViewAccess;
use App\Support\ViewRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * HEMODIÁLISIS (bandera de instancia features.hemodialisis): lo que la unidad necesita para operar.
 *
 *  - Apagada la bandera no existe nada: rutas 404, sin menú, sin permiso en el editor, sin pestaña.
 *  - Un esquema (días + turno + puesto, por un periodo) genera sus sesiones como estudios AGENDADOS
 *    con costo por convenio; un choque de puesto o de paciente rechaza todo.
 *  - Mover o cancelar UNA sesión no toca el resto de la serie.
 *  - La nota valida rangos; enfermería firma y congela su parte; el médico cierra y sella; corregir
 *    crea una versión nueva (la firmada se conserva con is_current NULL).
 *  - Las sesiones registradas fuera del módulo (estudio + interpretación HTML) se ven y se imprimen como texto.
 *
 * Datos 100 % ficticios. «Hoy» es el lunes 26-oct-2026.
 */
class HemodialysisTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private StudyType $hdType;

    private Payer $payer;

    private DialysisStation $s1;

    private DialysisStation $s2;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-26 08:00:00');
        config(['features.hemodialisis' => true]);

        $this->branch = Branch::create(['name' => 'Unidad de prueba', 'is_main' => true]); // la Matriz: sin datos propios usa los sanitarios de la marca (BX-17)
        $modality = Modality::create(['name' => 'Hemodiálisis', 'code' => 'HD']);
        $this->hdType = StudyType::create(['modality_id' => $modality->id, 'name' => 'Hemodiálisis por fístula', 'is_interpretable' => false, 'active' => true]);
        $this->payer = Payer::create(['name' => 'Convenio ficticio', 'active' => true]);
        PriceList::create(['study_type_id' => $this->hdType->id, 'payer_id' => $this->payer->id, 'price' => 1500]);
        $this->s1 = DialysisStation::create(['branch_id' => $this->branch->id, 'name' => 'Sillón 1', 'kind' => 'sillon']);
        $this->s2 = DialysisStation::create(['branch_id' => $this->branch->id, 'name' => 'Sillón 2', 'kind' => 'sillon']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Bandera ──────────────────────────────────────────────────────────────────────────────

    public function test_con_la_bandera_apagada_no_se_ve_nada(): void
    {
        config(['features.hemodialisis' => false]);
        $admin = $this->user(UserRole::ADMIN);
        $patient = $this->patient();

        $this->actingAs($admin)->get('/hemodialisis')->assertNotFound();
        $this->actingAs($admin)->post('/hemodialisis/esquemas', $this->schedulePayload($patient))->assertNotFound();
        $this->assertSame(0, Study::count());

        $this->assertNotContains('menu.hemodialisis', ViewRegistry::keys(), 'El editor de permisos no debe mostrar la vista.');
        $this->assertArrayNotHasKey('menu.hemodialisis', ViewAccess::for($admin), 'El menú no debe mostrar el módulo.');

        $this->actingAs($admin)->get("/patients/{$patient->id}/expediente")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Expediente')->where('hemodialysis', null));

        // Encendida, la misma cuenta sí lo ve.
        config(['features.hemodialisis' => true]);
        $this->assertTrue(ViewAccess::for($admin)['menu.hemodialisis']);
        $this->actingAs($admin)->get('/hemodialisis')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Hemodialisis/Index')->has('shifts', 3));
    }

    // ── Esquemas y serie ─────────────────────────────────────────────────────────────────────

    public function test_el_esquema_genera_la_serie_de_sesiones_sin_capturarlas(): void
    {
        $recepcion = $this->user(UserRole::RECEPCION);
        $medico = $this->user(UserRole::MEDICO);
        $patient = $this->patient();

        // L-M-V, turno 1, sillón 1, dos semanas (2 al 15 de noviembre): 6 sesiones.
        $this->actingAs($recepcion)->post('/hemodialisis/esquemas', $this->schedulePayload($patient, ['physician_id' => $medico->id]))
            ->assertSessionHasNoErrors();

        $schedule = DialysisSchedule::firstOrFail();
        $this->assertSame([1, 3, 5], $schedule->weekdays);
        $sessions = DialysisSession::orderBy('session_date')->get();
        $this->assertSame(
            ['2026-11-02', '2026-11-04', '2026-11-06', '2026-11-09', '2026-11-11', '2026-11-13'],
            $sessions->pluck('session_date')->all(),
        );
        $this->assertSame($sessions->pluck('session_date')->all(), $sessions->pluck('series_date')->all());

        $study = $sessions->first()->study;
        $this->assertSame(StudyStatus::AGENDADO, $study->status);
        $this->assertSame('2026-11-02 07:30', $study->study_date->format('Y-m-d H:i'));
        $this->assertSame('2026-11-02 11:30', $study->scheduled_end->format('Y-m-d H:i'));
        $this->assertSame($medico->id, (int) $study->radiologist_id, 'El nefrólogo queda como médico asignado.');
        $this->assertSame([$this->hdType->id], $study->studyTypes->pluck('id')->all());
        $this->assertEquals(1500.0, $study->totalPrice(), 'El precio sale del convenio, en el servidor.');
        $this->assertSame(6, Study::where('payer_id', $this->payer->id)->count());

        $log = AuditLog::where('action', 'HD_SCHEDULE_CREATE')->firstOrFail();
        $this->assertSame($patient->id, (int) $log->patient_id);
        $this->assertCount(6, $log->new_values['study_ids']);

        // El tablero del día muestra la ocupación del turno.
        $this->actingAs($recepcion)->get('/hemodialisis?dia=2026-11-04')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Hemodialisis/Index')
                ->where('capacity', 2)
                ->where('occupancy.2026-11-04.1', 1)
                ->where('occupancy.2026-11-05.1', 0)
                ->has('sessions', 1)
                ->where('sessions.0.station_id', $this->s1->id)
                ->where('sessions.0.patient.id', $patient->id));
    }

    public function test_un_choque_de_puesto_o_de_paciente_rechaza_todo_el_esquema(): void
    {
        $recepcion = $this->user(UserRole::RECEPCION);
        $a = $this->patient('Ana');
        $b = $this->patient('Beto');
        $this->actingAs($recepcion)->post('/hemodialisis/esquemas', $this->schedulePayload($a))->assertSessionHasNoErrors();

        // Mismo sillón y turno en martes-jueves-sábado... y el viernes 6: choca → nada se genera.
        $this->actingAs($recepcion)->post('/hemodialisis/esquemas', $this->schedulePayload($b, ['weekdays' => [2, 4, 5]]))
            ->assertSessionHasErrors('station_id');
        $this->assertSame(0, Study::where('patient_id', $b->id)->count());
        $this->assertSame(1, DialysisSchedule::count());

        // Otro turno del mismo sillón sí cabe.
        $this->actingAs($recepcion)->post('/hemodialisis/esquemas', $this->schedulePayload($b, ['weekdays' => [2, 4, 5], 'shift' => 2]))
            ->assertSessionHasNoErrors();
        $this->assertSame(6, Study::where('patient_id', $b->id)->count());

        // El mismo paciente no puede tener dos sesiones el mismo día (otro sillón, otro turno).
        $this->actingAs($recepcion)->post('/hemodialisis/esquemas', $this->schedulePayload($a, ['station_id' => $this->s2->id, 'shift' => 3]))
            ->assertSessionHasErrors('patient_id');
    }

    public function test_mover_una_sesion_no_rompe_la_serie(): void
    {
        $recepcion = $this->user(UserRole::RECEPCION);
        $a = $this->patient('Ana');
        $this->actingAs($recepcion)->post('/hemodialisis/esquemas', $this->schedulePayload($a))->assertSessionHasNoErrors();
        $wednesday = DialysisSession::where('session_date', '2026-11-04')->firstOrFail();
        $before = DialysisSession::where('id', '!=', $wednesday->id)->orderBy('id')->get(['id', 'session_date', 'shift', 'station_id'])->toArray();

        $this->actingAs($recepcion)->put("/hemodialisis/sesiones/{$wednesday->id}/mover", [
            'session_date' => '2026-11-05', 'shift' => 2, 'station_id' => $this->s2->id, 'reason' => 'Paciente pidió cambio',
        ])->assertSessionHasNoErrors();

        $moved = $wednesday->fresh();
        $this->assertSame('2026-11-05', $moved->session_date);
        $this->assertSame('2026-11-04', $moved->series_date, 'La fecha original en la serie no cambia.');
        $this->assertSame($wednesday->dialysis_schedule_id, $moved->dialysis_schedule_id);
        $this->assertNotNull($moved->moved_at);
        $this->assertSame('2026-11-05 12:00', $moved->study->study_date->format('Y-m-d H:i'));
        $this->assertSame($before, DialysisSession::where('id', '!=', $wednesday->id)->orderBy('id')->get(['id', 'session_date', 'shift', 'station_id'])->toArray(),
            'Las demás sesiones de la serie quedan igual.');
        $this->assertDatabaseHas('audit_log', ['action' => 'HD_SESSION_MOVE', 'study_id' => $moved->study_id]);

        // A un lugar ocupado no se mueve; tampoco al día de otra sesión del mismo paciente.
        $b = $this->patient('Beto');
        $this->actingAs($recepcion)->post('/hemodialisis/sesiones', $this->singlePayload($b, ['session_date' => '2026-11-10', 'shift' => 1]))->assertSessionHasNoErrors();
        $monday = DialysisSession::where('session_date', '2026-11-09')->firstOrFail();
        $this->actingAs($recepcion)->put("/hemodialisis/sesiones/{$monday->id}/mover", ['session_date' => '2026-11-10', 'shift' => 1, 'station_id' => $this->s1->id])
            ->assertSessionHasErrors('station_id');
        $this->actingAs($recepcion)->put("/hemodialisis/sesiones/{$monday->id}/mover", ['session_date' => '2026-11-11', 'shift' => 3, 'station_id' => $this->s2->id])
            ->assertSessionHasErrors('patient_id');

        // El capturista agrega pero no mueve.
        $this->actingAs($this->user(UserRole::CAPTURISTA))
            ->put("/hemodialisis/sesiones/{$monday->id}/mover", ['session_date' => '2026-11-12', 'shift' => 1])
            ->assertForbidden();
    }

    public function test_cancelar_una_sesion_libera_el_cupo_y_deja_la_serie(): void
    {
        $recepcion = $this->user(UserRole::RECEPCION);
        $a = $this->patient('Ana');
        $this->actingAs($recepcion)->post('/hemodialisis/esquemas', $this->schedulePayload($a))->assertSessionHasNoErrors();
        $friday = DialysisSession::where('session_date', '2026-11-06')->firstOrFail();

        $this->actingAs($recepcion)->post("/hemodialisis/sesiones/{$friday->id}/cancelar", [])->assertSessionHasErrors('reason');
        $this->actingAs($recepcion)->post("/hemodialisis/sesiones/{$friday->id}/cancelar", ['reason' => 'Hospitalizado'])->assertSessionHasNoErrors();

        $this->assertSame(StudyStatus::CANCELADO, $friday->study->fresh()->status);
        $this->assertSame('Hospitalizado', $friday->study->fresh()->cancel_reason);
        $this->assertSame(5, Study::where('status', StudyStatus::AGENDADO->value)->count());
        $this->assertSame(6, DialysisSession::where('dialysis_schedule_id', $friday->dialysis_schedule_id)->count());

        // El sillón 1, turno 1, del viernes quedó libre.
        $b = $this->patient('Beto');
        $this->actingAs($recepcion)->post('/hemodialisis/sesiones', $this->singlePayload($b, ['session_date' => '2026-11-06', 'shift' => 1]))
            ->assertSessionHasNoErrors();
    }

    public function test_terminar_un_esquema_cancela_solo_lo_pendiente_desde_la_fecha(): void
    {
        $recepcion = $this->user(UserRole::RECEPCION);
        $a = $this->patient('Ana');
        $this->actingAs($recepcion)->post('/hemodialisis/esquemas', $this->schedulePayload($a))->assertSessionHasNoErrors();
        $schedule = DialysisSchedule::firstOrFail();

        $this->actingAs($recepcion)->post("/hemodialisis/esquemas/{$schedule->id}/terminar", ['from' => '2026-11-09', 'reason' => 'Cambio de unidad'])
            ->assertSessionHasNoErrors();

        $this->assertSame(3, Study::where('status', StudyStatus::CANCELADO->value)->count());
        $this->assertSame(3, Study::where('status', StudyStatus::AGENDADO->value)->count());
        $this->assertSame('2026-11-08', $schedule->fresh()->ends_on->toDateString());
        $this->assertNotNull($schedule->fresh()->ended_at);
    }

    // ── Nota de sesión ───────────────────────────────────────────────────────────────────────

    public function test_la_nota_valida_rangos_firma_por_partes_y_se_versiona(): void
    {
        $study = $this->scheduledStudy();
        $enfermera = $this->user(UserRole::TECNICO);
        $medico = $this->user(UserRole::MEDICO);
        $url = "/hemodialisis/sesion/{$study->id}/nota";

        // Rangos: QB fuera de rango y TA diastólica mayor que la sistólica.
        $this->actingAs($enfermera)->put($url, [...$this->nursing(), 'qb_ml_min' => 50])->assertSessionHasErrors('qb_ml_min');
        $this->actingAs($enfermera)->put($url, [...$this->nursing(), 'pre_bp_dia' => 170])->assertSessionHasErrors('pre_bp_dia');
        $this->actingAs($enfermera)->put($url, [...$this->nursing(), 'pre_bp_sys' => 120, 'pre_bp_dia' => 130])->assertSessionHasErrors('pre_bp_dia');
        $this->actingAs($enfermera)->put($url, [...$this->nursing(), 'intra_controls' => [['hora' => '25:00']]])->assertSessionHasErrors('intra_controls.0.hora');
        $this->assertSame(0, HemodialysisNote::count());

        // Recepción no captura la nota.
        $this->actingAs($this->user(UserRole::RECEPCION))->put($url, $this->nursing())->assertForbidden();

        // Borrador incompleto: se guarda; la firma pide lo que falta.
        $this->actingAs($enfermera)->put($url, ['pre_weight_kg' => 72.4, 'previous_post_weight_kg' => 70.1])->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::EN_PROCESO, $study->fresh()->status);
        $this->assertSame('2.30', HemodialysisNote::firstOrFail()->interdialytic_gain_kg, 'Ganancia interdialítica calculada en el servidor.');
        $this->actingAs($enfermera)->post("{$url}/firma-enfermeria")->assertSessionHasErrors('note');

        // Completa y firma enfermería.
        $this->actingAs($enfermera)->put($url, $this->nursing())->assertSessionHasNoErrors();
        $this->actingAs($medico)->post("{$url}/firma-medica")->assertSessionHasErrors('note'); // antes que enfermería, no
        $this->actingAs($enfermera)->post("{$url}/firma-enfermeria")->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::EN_REVISION, $study->fresh()->status);

        // Lo firmado por enfermería ya no se edita en sitio.
        $this->actingAs($enfermera)->put($url, ['post_weight_kg' => 69.0])->assertSessionHasErrors('note');
        $this->assertSame('70.20', HemodialysisNote::firstOrFail()->post_weight_kg);

        // Enfermería no escribe la parte médica; el médico sí, y cierra.
        $this->actingAs($enfermera)->put($url, ['medical_evolution' => 'x'])->assertForbidden();
        $this->actingAs($medico)->post("{$url}/firma-medica")->assertSessionHasErrors('note'); // sin evolución
        $this->actingAs($medico)->put($url, ['medical_evolution' => 'Sesión sin complicaciones.', 'prognosis' => 'Reservado'])->assertSessionHasNoErrors();
        $this->actingAs($medico)->post("{$url}/firma-medica")->assertSessionHasNoErrors();

        $v1 = HemodialysisNote::firstOrFail();
        $this->assertTrue($v1->isClosed());
        $this->assertSame(StudyStatus::APROBADO, $study->fresh()->status);
        $this->assertDatabaseHas('document_seals', ['sealable_type' => HemodialysisNote::class, 'sealable_id' => $v1->id]);
        $this->assertSame(SealVerifier::INTACT, app(SealVerifier::class)->verifyDocument($v1)['status'], 'El sello se verifica contra la base.');

        // Cerrada: nada se edita; corregir crea v2 sin firmas y conserva v1.
        $this->actingAs($medico)->put($url, ['prognosis' => 'Bueno'])->assertSessionHasErrors('note');
        $this->actingAs($medico)->post("{$url}/corregir", [])->assertSessionHasErrors('reason');
        $this->actingAs($medico)->post("{$url}/corregir", ['reason' => 'Peso post mal capturado'])->assertSessionHasNoErrors();

        $v1->refresh();
        $v2 = HemodialysisNote::where('is_current', true)->firstOrFail();
        $this->assertNull($v1->is_current, 'versión vieja: NULL, nunca false');
        $this->assertTrue($v1->isClosed(), 'La versión firmada se conserva tal cual.');
        $this->assertSame(2, $v2->version);
        $this->assertNull($v2->nurse_signed_at);
        $this->assertSame('70.20', $v2->post_weight_kg);
        $this->actingAs($enfermera)->put($url, ['post_weight_kg' => 69.9])->assertSessionHasNoErrors();
        $this->assertSame('69.90', $v2->fresh()->post_weight_kg);

        foreach (['HD_NOTE_SAVE', 'HD_NOTE_SIGN_NURSE', 'HD_NOTE_SIGN_PHYSICIAN', 'HD_NOTE_NEW_VERSION'] as $action) {
            $this->assertDatabaseHas('audit_log', ['action' => $action, 'study_id' => $study->id]);
        }
    }

    public function test_el_impreso_es_la_nota_medica_con_el_membrete_de_la_instancia(): void
    {
        // Todo dato del centro sale de la marca (en el servidor, del .env): aquí, valores ficticios.
        config(['brand.clinic_name' => 'Unidad Renal Ficticia', 'brand.legal_name' => 'Razón Social Ficticia, S.A. de C.V.',
            'brand.document_place' => 'Ciudad Ficticia', 'brand.sanitary_responsible' => 'Dr. Responsable Ficticio',
            'brand.sanitary_responsible_specialty' => 'Nefrología', 'brand.sanitary_responsible_license' => '0000001',
            'brand.sanitary_responsible_specialty_license' => '0000002',
            // Peor caso del membrete (BX): domicilio y contacto que ocupan dos renglones y un puesto con máquina
            // que parte el renglón «Sesión» de la ficha; el título no debe encimarse con la ficha.
            'brand.address' => 'Av. Ficticia Prolongación 3102, Col. Centro Ficticio, C.P. 00000, Ciudad Ficticia, Estado Ficticio',
            'brand.contact_phone' => '(000) 000 0000 · (000) 000 0001', 'brand.schedule' => 'Lunes a sábado 6:00–22:00',
            'brand.website' => 'unidad-ficticia.example/hemodialisis']);
        $this->s1->update(['name' => 'Sillón de prueba con nombre largo', 'machine' => 'Máquina ficticia 01']);
        $study = $this->scheduledStudy();
        $enfermera = $this->user(UserRole::TECNICO);
        $medico = $this->user(UserRole::MEDICO);
        $medico->forceFill(['specialty' => 'Nefrología', 'professional_id' => '1111111', 'specialty_professional_id' => '2222222'])->save();
        $url = "/hemodialisis/sesion/{$study->id}/nota";

        // Borrador: el impreso lo dice.
        // Una nota completa y realista (4 controles, observaciones e indicaciones) cabe en una hoja (BM-12).
        $controls = collect(['08:00', '09:00', '10:00', '11:00'])->map(fn ($h) => ['hora' => $h, 'ta_sys' => 135, 'ta_dia' => 85, 'fc' => 78, 'qb' => 350, 'pv' => 150, 'nota' => 'Sin cambios'])->all();
        $this->actingAs($enfermera)->put($url, [...$this->nursing(), 'intra_controls' => $controls,
            'nursing_notes' => 'Paciente tranquila durante la sesión; acceso funcional; se retiran agujas sin sangrado.'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('BORRADOR SIN FIRMAS', $this->renderNote($study));

        $this->actingAs($enfermera)->post("{$url}/firma-enfermeria")->assertSessionHasNoErrors();
        $this->actingAs($medico)->put($url, ['medical_evolution' => "Sesión sin complicaciones.\nTolera ultrafiltración programada.",
            'medical_plan' => 'Continuar esquema actual. Control de laboratorio mensual.', 'prognosis' => 'Bueno'])->assertSessionHasNoErrors();
        $this->actingAs($medico)->post("{$url}/firma-medica")->assertSessionHasNoErrors();

        $response = $this->actingAs($enfermera)->get("{$url}.pdf");
        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        // Una sola hoja: antes las firmas y el sello saltaban solos a una segunda hoja casi vacía (BM-12).
        $this->assertSame(1, preg_match_all('#/Type\s*/Page(?!s)#', (string) $response->getContent()));
        $this->assertStringContainsString("Nota medica HD-{$study->id}.pdf", (string) $response->headers->get('Content-Disposition'));
        $this->assertDatabaseHas('audit_log', ['action' => 'HD_NOTE_PDF', 'study_id' => $study->id]);

        $html = $this->renderNote($study);
        $seal = DocumentSeal::where('sealable_type', HemodialysisNote::class)->firstOrFail();
        foreach ([
            'NOTA MÉDICA', 'Unidad Renal Ficticia', 'Razón Social Ficticia, S.A. de C.V.', 'Ciudad Ficticia, a 26 de octubre de 2026',
            'Responsable sanitario: Dr. Responsable Ficticio, Nefrología, cédula profesional 0000001, cédula de especialidad 0000002',
            'Evolución de hemodiálisis', 'Peso postdiálisis calculado', '70.10', 'Elaboró: enfermería',
            'Cédula profesional: 1111111', 'Cédula de especialidad: 2222222', 'SELLO ELECTRÓNICO', strtoupper(substr($seal->seal_hash, 0, 16)),
        ] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }
        $this->assertStringNotContainsString('BORRADOR', $html, 'Cerrada, ya no es borrador.');
        $this->assertStringNotContainsString('data:image/svg', $html, 'La nota médica no lleva QR ni credenciales.');
    }

    /** HTML del impreso con los mismos datos que arma HemodialysisNoteController::pdf. */
    public function test_solo_el_administrador_da_de_alta_y_modifica_puestos(): void
    {
        // BM-10 (decisión de producto, 2026-10-24): los puestos son catálogo; los demás los ven en solo lectura.
        $nuevo = ['name' => 'Sillón 9', 'kind' => 'sillon', 'branch_id' => $this->branch->id];
        foreach ([UserRole::RECEPCION, UserRole::ADMINISTRATIVO] as $role) {
            $user = $this->user($role);
            $this->actingAs($user)->post('/hemodialisis/puestos', $nuevo)->assertForbidden();
            $this->actingAs($user)->put("/hemodialisis/puestos/{$this->s1->id}", ['name' => 'Otro', 'kind' => 'sillon', 'active' => true])->assertForbidden();
            $this->actingAs($user)->get('/hemodialisis')->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('can.puestos', false));
        }
        $this->assertDatabaseMissing('dialysis_stations', ['name' => 'Sillón 9']);
        $this->assertSame('Sillón 1', $this->s1->fresh()->name);

        $admin = $this->user(UserRole::ADMIN);
        $this->actingAs($admin)->get('/hemodialisis')->assertInertia(fn (Assert $page) => $page->where('can.puestos', true));
        $this->actingAs($admin)->post('/hemodialisis/puestos', $nuevo)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('dialysis_stations', ['name' => 'Sillón 9', 'branch_id' => $this->branch->id]);
        $this->actingAs($admin)->put("/hemodialisis/puestos/{$this->s1->id}", ['name' => 'Sillón 1A', 'kind' => 'sillon', 'active' => true])->assertSessionHasNoErrors();
        $this->assertSame('Sillón 1A', $this->s1->fresh()->name);
    }

    public function test_el_medico_de_hemodialisis_abre_el_expediente_pero_no_la_lista_de_pacientes(): void
    {
        // BM-11: el nefrólogo revisa la evolución antes de su nota; en radiología el médico sigue sin expediente.
        $medico = $this->user(UserRole::MEDICO);
        $patient = $this->patient('Expediente HD');

        // BM-16: sin la lista de Pacientes, el botón de volver lleva a Hemodiálisis (no a un 403).
        $this->actingAs($medico)->get("/patients/{$patient->id}/expediente")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('auth.views', fn ($v) => ($v['menu.pacientes'] ?? false) === false
                && ($v['menu.hemodialisis'] ?? false) === true));
        $vue = (string) file_get_contents(resource_path('js/Pages/Expediente.vue'));
        $this->assertStringContainsString("if (views.value['menu.pacientes']) return { href: '/patients'", $vue);
        $this->assertStringContainsString('v-if="backLink"', $vue);
        $this->actingAs($medico)->post("/patients/{$patient->id}/allergies", ['substance' => 'Heparina', 'severity' => 'grave'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('patient_allergies', ['patient_id' => $patient->id, 'substance' => 'Heparina']);
        $this->actingAs($medico)->get('/patients')->assertForbidden();

        config(['features.hemodialisis' => false]);
        $this->actingAs($medico)->get("/patients/{$patient->id}/expediente")->assertForbidden();
    }

    public function test_bx_sin_procedimientos_de_radiologia_en_hemodialisis(): void
    {
        // BX: «Procedimientos» abría el editor de interpretación radiológica. En hemodiálisis no existe para
        // ningún rol (ni el Administrador) y sus rutas de captura responden 404; la nota de la sesión sigue.
        $study = $this->scheduledStudy();
        $admin = $this->user(UserRole::ADMIN);
        foreach ([$admin, $this->user(UserRole::MEDICO), $this->user(UserRole::TECNICO), $this->user(UserRole::RECEPCION)] as $user) {
            $views = ViewAccess::for($user);
            $this->assertFalse($views['menu.interpretaciones'], $user->role->name);
            $this->assertFalse($views['proc.interpretacion'], $user->role->name);
            foreach (['/interpretations', '/procedimientos', '/main/estudios'] as $url) {
                $this->actingAs($user)->get($url)->assertNotFound();
            }
        }
        $this->actingAs($admin)->post('/interpretations', ['study_id' => $study->id])->assertNotFound();
        $this->actingAs($admin)->post('/interpretations/preliminar', ['study_id' => $study->id])->assertNotFound();
        $this->actingAs($admin)->post("/studies/{$study->id}/open")->assertNotFound();
        $this->actingAs($admin)->post('/interpretations/dictate/segment')->assertNotFound();
        $this->assertSame(StudyStatus::AGENDADO, $study->fresh()->status, 'Abrirlo desde Procedimientos ya no lo mueve.');

        // El flujo de hemodiálisis no depende de esas rutas: nota, firmas y su PDF.
        $enfermera = $this->user(UserRole::TECNICO);
        $medico = $this->user(UserRole::MEDICO);
        $url = "/hemodialisis/sesion/{$study->id}/nota";
        $this->actingAs($enfermera)->put($url, $this->nursing())->assertSessionHasNoErrors();
        $this->actingAs($enfermera)->post("{$url}/firma-enfermeria")->assertSessionHasNoErrors();
        $this->actingAs($medico)->put($url, ['medical_evolution' => 'Sin complicaciones.', 'medical_plan' => 'Continuar.', 'prognosis' => 'Bueno'])->assertSessionHasNoErrors();
        $this->actingAs($medico)->post("{$url}/firma-medica")->assertSessionHasNoErrors();
        $this->actingAs($enfermera)->get("{$url}.pdf")->assertOk();

        // Editor de plantillas sin pestañas de Procedimientos; el tablero no manda a /interpretations.
        $this->actingAs($admin)->get('/configuracion')->assertInertia(fn (Assert $page) => $page
            ->where('viewGroups', fn ($groups) => ! collect($groups)->pluck('group')->contains('Procedimientos')
                && ! collect($groups)->pluck('views')->flatten(1)->pluck('key')->contains('menu.interpretaciones')));
        $this->assertSame('/hemodialisis', \App\Support\DashboardWidgets::byKey()['mis_asignados']['link']);
        $this->assertStringContainsString('v-if="hasProcViews"', (string) file_get_contents(resource_path('js/Pages/Settings.vue')));

        // la instancia principal (sin hemodiálisis) queda igual.
        config(['features.hemodialisis' => false]);
        $this->assertTrue(ViewAccess::for($admin)['menu.interpretaciones']);
        $this->actingAs($admin)->get('/interpretations')->assertOk();
        $this->assertSame('/interpretations', \App\Support\DashboardWidgets::byKey()['mis_asignados']['link']);
        $this->actingAs($admin)->get('/configuracion')->assertInertia(fn (Assert $page) => $page
            ->where('viewGroups', fn ($groups) => collect($groups)->pluck('group')->contains('Procedimientos')));
    }

    public function test_bx_proxima_y_realizadas_del_expediente(): void
    {
        // BX: «Próxima» apuntaba a una sesión ya cerrada con fecha futura y «Realizadas» no la contaba.
        // Próxima = la siguiente no cerrada ni cancelada desde hoy; Realizadas = con nota cerrada, sin
        // importar la fecha (las registradas fuera del módulo con su nota previa aprobada también cuentan).
        $patient = $this->patient('Resumen');
        $recepcion = $this->user(UserRole::RECEPCION);
        $enfermera = $this->user(UserRole::TECNICO);
        $medico = $this->user(UserRole::MEDICO);
        $session = function (string $date, int $station) use ($patient, $recepcion): Study {
            $this->actingAs($recepcion)->post('/hemodialisis/sesiones', $this->singlePayload($patient, [
                'session_date' => $date, 'station_id' => $station === 1 ? $this->s1->id : $this->s2->id,
            ]))->assertSessionHasNoErrors();

            return Study::where('patient_id', $patient->id)->whereDate('study_date', $date)->latest('id')->firstOrFail();
        };
        $close = function (Study $study) use ($enfermera, $medico): void {
            $url = "/hemodialisis/sesion/{$study->id}/nota";
            $this->actingAs($enfermera)->put($url, $this->nursing())->assertSessionHasNoErrors();
            $this->actingAs($enfermera)->post("{$url}/firma-enfermeria")->assertSessionHasNoErrors();
            $this->actingAs($medico)->put($url, ['medical_evolution' => 'Sin complicaciones.', 'medical_plan' => 'Continuar.', 'prognosis' => 'Bueno'])->assertSessionHasNoErrors();
            $this->actingAs($medico)->post("{$url}/firma-medica")->assertSessionHasNoErrors();
        };

        $close($session('2026-10-19', 1));                          // pasada y cerrada: cuenta
        $session('2026-10-21', 1);                                   // pasada sin cerrar: no cuenta
        $today = $session('2026-10-26', 1);                          // hoy, cancelada: no es la próxima
        $this->actingAs($recepcion)->post("/hemodialisis/sesiones/{$today->dialysisSession->id}/cancelar", ['reason' => 'Prueba'])->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::CANCELADO, $today->fresh()->status);
        $close($session('2026-10-28', 2));                          // futura y cerrada: cuenta, no es la próxima
        $session('2026-10-30', 1);                                   // futura sin cerrar: la próxima
        $session('2026-11-02', 1);

        // Registrada fuera del módulo con su nota previa aprobada.
        $legacyType = StudyType::create(['modality_id' => $this->hdType->modality_id, 'name' => 'HEMODIALISIS', 'is_interpretable' => true, 'active' => false]);
        $legacy = Study::create(['patient_id' => $patient->id, 'branch_id' => $this->branch->id, 'payer_id' => $this->payer->id,
            'study_date' => '2026-09-14 07:30:00', 'status' => StudyStatus::APROBADO]);
        $legacy->studyTypes()->attach($legacyType->id);
        Interpretation::create(['study_id' => $legacy->id, 'study_type_id' => $legacyType->id, 'user_id' => $recepcion->id,
            'text' => '<p>Nota ficticia</p>', 'is_current' => true, 'version' => 1, 'status' => 11, 'approved_at' => '2026-09-14 12:00:00']);

        $summary = app(\App\Domain\Hemodialysis\DialysisHistory::class)->forPatient($patient->id)['summary'];
        $this->assertSame(3, $summary['total']);
        $this->assertStringStartsWith('2026-10-30', (string) $summary['next_date']);

        $this->actingAs($recepcion)->get("/patients/{$patient->id}/expediente")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('hemodialysis.summary.total', 3)
                ->where('hemodialysis.summary.next_date', fn ($d) => str_starts_with((string) $d, '2026-10-30')));
    }

    private function renderNote(Study $study): string
    {
        $study = $study->fresh(['patient', 'payer', 'studyTypes', 'radiologist', 'dialysisSession.station', 'currentHemodialysisNote.nurseSigner', 'currentHemodialysisNote.physicianSigner']);
        $note = $study->currentHemodialysisNote;

        return view('pdf.hemodialysis-session', [
            'study' => $study, 'patient' => $study->patient, 'session' => $study->dialysisSession, 'note' => $note,
            'legacy' => [], 'shiftLabel' => 'Turno 1 (07:30–11:30)',
            'seal' => $note->isClosed() ? DocumentSeal::where('sealable_type', HemodialysisNote::class)->where('sealable_id', $note->id)->first() : null,
        ])->render();
    }

    // ── Sesiones registradas fuera del módulo ─────────────────────────────────────────────────

    public function test_las_sesiones_de_fuera_del_modulo_se_ven_en_el_expediente_sin_romperse(): void
    {
        $recepcion = $this->user(UserRole::RECEPCION);
        $patient = $this->patient();
        $legacyType = StudyType::create(['modality_id' => $this->hdType->modality_id, 'name' => 'HEMODIALISIS', 'is_interpretable' => true, 'active' => false]);
        $medication = StudyType::create(['modality_id' => $this->hdType->modality_id, 'name' => 'Heparina', 'is_interpretable' => false, 'active' => true]);
        $study = Study::create([
            'patient_id' => $patient->id, 'branch_id' => $this->branch->id, 'payer_id' => $this->payer->id,
            'study_date' => '2026-09-14 07:30:00', 'status' => StudyStatus::APROBADO,
        ]);
        $study->studyTypes()->attach([$legacyType->id, $medication->id]);
        Interpretation::create([
            'study_id' => $study->id, 'study_type_id' => $legacyType->id, 'user_id' => $recepcion->id,
            'text' => '<p>EVOLUCI&Oacute;N DE HEMODI&Aacute;LISIS</p><ul><li>QB 350</li><li>Peso seco 68</li></ul><script>alert(1)</script>',
            'is_current' => true, 'version' => 1, 'status' => 11, 'approved_at' => '2026-09-14 12:00:00',
        ]);
        // Un traslado en ambulancia del mismo catálogo NO es una sesión.
        $other = Study::create(['patient_id' => $patient->id, 'branch_id' => $this->branch->id, 'payer_id' => $this->payer->id, 'study_date' => '2026-09-15 09:00:00', 'status' => StudyStatus::ENTREGADO]);
        $other->studyTypes()->attach(StudyType::create(['modality_id' => $this->hdType->modality_id, 'name' => 'Traslado en ambulancia', 'active' => true])->id);

        $this->actingAs($recepcion)->get("/patients/{$patient->id}/expediente")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Expediente')
                ->has('hemodialysis.sessions', 1)
                ->where('hemodialysis.sessions.0.study_id', $study->id)
                ->where('hemodialysis.sessions.0.source', 'anterior')
                ->where('hemodialysis.sessions.0.note_state', 'anterior')
                ->where('hemodialysis.sessions.0.legacy_excerpt', "EVOLUCIÓN DE HEMODIÁLISIS\n\n• QB 350\n• Peso seco 68")
                // Terminología de la instancia (BM-06): en hemodiálisis «Aprobado» es la nota cerrada.
                ->where('statusLabels.'.StudyStatus::APROBADO->value, 'Nota cerrada'));

        $this->actingAs($recepcion)->get("/hemodialisis/sesion/{$study->id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Hemodialisis/Session')
                ->where('note', null)
                ->where('can.capture', false)
                ->has('legacy', 1));
        $this->actingAs($recepcion)->get("/hemodialisis/sesion/{$study->id}/nota.pdf")->assertOk();

        // En solo lectura: no se captura nota estructurada sobre una sesión con nota previa aprobada.
        $this->actingAs($this->user(UserRole::TECNICO))->put("/hemodialisis/sesion/{$study->id}/nota", $this->nursing())->assertNotFound();
        // Un estudio que no es sesión no se abre en el módulo.
        $this->actingAs($recepcion)->get("/hemodialisis/sesion/{$other->id}")->assertNotFound();
    }

    /**
     * BM-03: las sesiones registradas fuera del módulo (estudios con tipo de sesión, sin dialysis_sessions) salen en el tablero del
     * día y cuentan en la ocupación; el turno sale de la hora, sin hora van «Sin turno», y son de solo lectura.
     */
    public function test_bm03_el_tablero_muestra_las_sesiones_de_fuera_del_modulo(): void
    {
        $recepcion = $this->user(UserRole::RECEPCION);
        $legacyType = StudyType::create(['modality_id' => $this->hdType->modality_id, 'name' => 'HEMODIALISIS FISTULA', 'active' => false]);
        $traslado = StudyType::create(['modality_id' => $this->hdType->modality_id, 'name' => 'Traslado', 'active' => true]);
        $mk = function (string $when, StudyType $type, array $over = []) {
            $st = Study::create([
                'patient_id' => $this->patient('Migrado')->id, 'branch_id' => $this->branch->id, 'payer_id' => $this->payer->id,
                'study_date' => $when, 'status' => StudyStatus::AGENDADO, ...$over,
            ]);
            $st->studyTypes()->attach($type->id);

            return $st;
        };
        $t1 = $mk('2026-10-26 07:45:00', $legacyType);
        $t2 = $mk('2026-10-26 13:10:00', $legacyType);
        $sinHora = $mk('2026-10-26 00:00:00', $legacyType);
        $cancelada = $mk('2026-10-26 08:00:00', $legacyType, ['status' => StudyStatus::CANCELADO]);
        $mk('2026-10-26 09:00:00', $traslado); // no es sesión
        $mk('2026-10-28 16:30:00', $legacyType); // otro día de la semana
        $otraSede = Study::create(['patient_id' => $this->patient()->id, 'branch_id' => Branch::create(['name' => 'Otra'])->id,
            'payer_id' => $this->payer->id, 'study_date' => '2026-10-26 07:45:00', 'status' => StudyStatus::AGENDADO]);
        $otraSede->studyTypes()->attach($legacyType->id);
        // Una agendada en el módulo sigue saliendo una sola vez.
        $this->actingAs($recepcion)->post('/hemodialisis/sesiones', $this->singlePayload($this->patient(), ['session_date' => '2026-10-26']))
            ->assertSessionHasNoErrors();

        $this->actingAs($recepcion)->get('/hemodialisis?dia=2026-10-26')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Hemodialisis/Index')
                ->has('sessions', 5)
                ->where('sessions', function ($rows) use ($t1, $t2, $sinHora, $cancelada) {
                    $by = collect($rows)->keyBy('study_id');

                    return $by[$t1->id]['shift'] === 1 && $by[$t1->id]['imported'] === true && $by[$t1->id]['station_id'] === null
                        && $by[$t2->id]['shift'] === 2
                        && $by[$sinHora->id]['shift'] === null
                        && $by[$cancelada->id]['cancelled'] === true
                        && collect($rows)->where('imported', false)->count() === 1;
                })
                // Turno 1: la del módulo + la de fuera del módulo de 07:45 (la cancelada no cuenta); turno 2: 13:10; miércoles: 16:30.
                ->where('occupancy.2026-10-26.1', 2)
                ->where('occupancy.2026-10-26.2', 1)
                ->where('occupancy.2026-10-28.3', 1));
    }

    public function test_bm03_turno_por_hora(): void
    {
        $this->assertSame(1, \App\Support\Hemodialysis::shiftAt(Carbon::parse('2026-10-26 07:30')));
        $this->assertSame(2, \App\Support\Hemodialysis::shiftAt(Carbon::parse('2026-10-26 11:50')));
        $this->assertSame(3, \App\Support\Hemodialysis::shiftAt(Carbon::parse('2026-10-26 16:00')));
        $this->assertSame(1, \App\Support\Hemodialysis::shiftAt(Carbon::parse('2026-10-26 06:00')));
        $this->assertSame(3, \App\Support\Hemodialysis::shiftAt(Carbon::parse('2026-10-26 21:00')));
        $this->assertNull(\App\Support\Hemodialysis::shiftAt(Carbon::parse('2026-10-26 00:00:00')));
    }

    /**
     * BM-04: sin sesión previa, `defaults` viaja como null (no `[]`), y la pantalla lee solo propiedades propias:
     * con `[]` el campo «Filtro (dializador)» se precargaba con el código de Array.prototype.filter.
     */
    public function test_bm04_sin_sesion_previa_no_hay_valores_por_omision(): void
    {
        $study = $this->scheduledStudy();

        $this->actingAs($this->user(UserRole::TECNICO))->get("/hemodialisis/sesion/{$study->id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Hemodialisis/Session')
                ->where('note', null)
                ->where('defaults', null));

        $vue = (string) file_get_contents(resource_path('js/Pages/Hemodialisis/Session.vue'));
        $this->assertStringContainsString('Object.hasOwn(source, k)', $vue);
        $this->assertStringContainsString('!Array.isArray(rawSource)', $vue);
    }

    /** BM-05: Recepción abre la nota sin poder capturar ninguna parte y la pantalla lo dice (solo lectura). */
    public function test_bm05_recepcion_ve_la_nota_en_solo_lectura(): void
    {
        $study = $this->scheduledStudy();

        $this->actingAs($this->user(UserRole::RECEPCION))->get("/hemodialisis/sesion/{$study->id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Hemodialisis/Session')
                ->where('can.nursing', false)
                ->where('can.medical', false));
        $this->actingAs($this->user(UserRole::RECEPCION))->put("/hemodialisis/sesion/{$study->id}/nota", $this->nursing())
            ->assertForbidden();

        $vue = (string) file_get_contents(resource_path('js/Pages/Hemodialisis/Session.vue'));
        $this->assertStringContainsString('const readOnlyRole = computed(() => !props.can.nursing && !props.can.medical);', $vue);
        $this->assertStringContainsString('v-if="readOnlyRole"', $vue);
        $this->assertStringContainsString(':disabled="nursingLocked"', $vue);
    }

    /**
     * BM-13: una sesión registrada fuera del módulo que no se cerró (agendada a futuro, o con su
     * interpretación vacía sin aprobar) recibe la nota estructurada sin cancelarla ni reagendarla; la
     * que tiene su nota previa aprobada sigue de solo lectura.
     */
    public function test_bm13_la_sesion_de_fuera_del_modulo_sin_nota_se_captura_y_firma(): void
    {
        $legacyType = StudyType::create(['modality_id' => $this->hdType->modality_id, 'name' => 'HEMODIALISIS FISTULA', 'is_interpretable' => true, 'active' => false]);
        $enfermera = $this->user(UserRole::TECNICO);
        $medico = $this->user(UserRole::MEDICO);
        $study = Study::create([
            'patient_id' => $this->patient('Migrado')->id, 'branch_id' => $this->branch->id, 'payer_id' => $this->payer->id,
            'study_date' => '2026-10-26 07:45:00', 'status' => StudyStatus::AGENDADO,
        ]);
        $study->studyTypes()->attach($legacyType->id);
        // Interpretación vacía sin aprobar.
        Interpretation::create(['study_id' => $study->id, 'study_type_id' => $legacyType->id, 'user_id' => $medico->id,
            'text' => '', 'is_current' => true, 'version' => 1, 'status' => 1]);
        $url = "/hemodialisis/sesion/{$study->id}/nota";

        $this->actingAs($enfermera)->get("/hemodialisis/sesion/{$study->id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Hemodialisis/Session')
                ->where('study.session', null)
                ->where('note', null)
                ->where('can.capture', true));

        $this->actingAs($enfermera)->put($url, $this->nursing())->assertSessionHasNoErrors();
        $this->assertSame(StudyStatus::EN_PROCESO, $study->fresh()->status);
        $this->actingAs($enfermera)->post("{$url}/firma-enfermeria")->assertSessionHasNoErrors();
        $this->actingAs($medico)->put($url, ['medical_evolution' => 'Sesión sin complicaciones.'])->assertSessionHasNoErrors();
        $this->actingAs($medico)->post("{$url}/firma-medica")->assertSessionHasNoErrors();
        $this->assertTrue(HemodialysisNote::where('study_id', $study->id)->firstOrFail()->isClosed());
        $this->assertSame(StudyStatus::APROBADO, $study->fresh()->status);
        $this->actingAs($medico)->get("/hemodialisis/sesion/{$study->id}/nota.pdf")->assertOk();

        // Una cancelada no se captura.
        $cancelada = Study::create([
            'patient_id' => $this->patient('Migrado')->id, 'branch_id' => $this->branch->id, 'payer_id' => $this->payer->id,
            'study_date' => '2026-10-26 13:00:00', 'status' => StudyStatus::CANCELADO,
        ]);
        $cancelada->studyTypes()->attach($legacyType->id);
        $this->actingAs($enfermera)->get("/hemodialisis/sesion/{$cancelada->id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can.capture', false));
        $this->actingAs($enfermera)->put("/hemodialisis/sesion/{$cancelada->id}/nota", $this->nursing())->assertSessionHasErrors('note');
    }

    /** BM-12: la hora del control cabe completa («02:00 p.m.») y el cierre no lleva doble punto tras «p.m.». */
    public function test_bm12_hora_del_control_y_texto_del_cierre(): void
    {
        $vue = (string) file_get_contents(resource_path('js/Pages/Hemodialisis/Session.vue'));
        $this->assertStringContainsString('v-model="r.hora" type="time" class="w-36', $vue);
        $this->assertStringNotContainsString('physician_signed_at) }}. Sellada', $vue);
    }

    /** BM-17: el peso postdiálisis previo viene de la sesión anterior y no se cambia desde el formulario. */
    public function test_bm17_el_peso_previo_es_de_la_sesion_anterior(): void
    {
        $enfermera = $this->user(UserRole::TECNICO);
        $patient = $this->patient('Peso');
        $recepcion = $this->user(UserRole::RECEPCION);
        foreach (['2026-10-23', '2026-10-26'] as $day) {
            $this->actingAs($recepcion)->post('/hemodialisis/sesiones', $this->singlePayload($patient, ['session_date' => $day]))->assertSessionHasNoErrors();
        }
        [$prev, $today] = DialysisSession::orderBy('session_date')->get()->map->study->all();

        // Sin sesión previa con nota: enfermería lo captura.
        $this->actingAs($enfermera)->get("/hemodialisis/sesion/{$prev->id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('previousWeight', null));
        $this->actingAs($enfermera)->put("/hemodialisis/sesion/{$prev->id}/nota", $this->nursing())->assertSessionHasNoErrors();
        $this->actingAs($enfermera)->post("/hemodialisis/sesion/{$prev->id}/nota/firma-enfermeria")->assertSessionHasNoErrors();

        // Con sesión previa: el valor es el post de esa sesión (70.20) aunque el formulario mande otro.
        $this->actingAs($enfermera)->get("/hemodialisis/sesion/{$today->id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('previousWeight.study_id', $prev->id)
                ->where('previousWeight.post_weight_kg', '70.20'));
        $this->actingAs($enfermera)->put("/hemodialisis/sesion/{$today->id}/nota", [...$this->nursing(), 'previous_post_weight_kg' => 65])
            ->assertSessionHasNoErrors();
        $note = HemodialysisNote::where('study_id', $today->id)->firstOrFail();
        $this->assertSame('70.20', $note->previous_post_weight_kg);
        $this->assertSame('2.20', $note->interdialytic_gain_kg, 'La ganancia se calcula contra el peso de la sesión anterior.');

        $vue = (string) file_get_contents(resource_path('js/Pages/Hemodialisis/Session.vue'));
        $this->assertStringContainsString(':readonly="isFixedPrevious(fl.key)"', $vue);
    }

    // ── Integración con el resto del sistema ─────────────────────────────────────────────────

    public function test_una_sesion_cerrada_no_se_marca_en_retraso_y_el_esquema_viaja_al_unificar(): void
    {
        $study = $this->scheduledStudy();
        $study->update(['status' => StudyStatus::APROBADO]);
        Interpretation::create(['study_id' => $study->id, 'study_type_id' => $this->hdType->id, 'text' => 'x',
            'is_current' => true, 'version' => 1, 'status' => 11, 'approved_at' => now()->subDays(10)]);
        $this->artisan('studies:flag-overdue')->assertSuccessful();
        $this->assertSame(StudyStatus::APROBADO, $study->fresh()->status, 'Una sesión no se «entrega»: nunca queda en Retraso.');

        $recepcion = $this->user(UserRole::RECEPCION);
        $alias = $this->patient('Duplicado');
        $this->actingAs($recepcion)->post('/hemodialisis/esquemas', $this->schedulePayload($alias))->assertSessionHasNoErrors();
        $target = $this->patient('Vigente');
        $merge = app(\App\Domain\Patients\Services\PatientMergeService::class)->merge($alias, $target, $this->user(UserRole::ADMIN), 'Duplicado de prueba');

        $this->assertSame($target->id, (int) DialysisSchedule::firstOrFail()->patient_id);
        $this->assertSame(6, Study::where('patient_id', $target->id)->dialysisSessions()->count());
        app(\App\Domain\Patients\Services\PatientMergeService::class)->revert($merge, $this->user(UserRole::ADMIN), 'Prueba');
        $this->assertSame($alias->id, (int) DialysisSchedule::firstOrFail()->patient_id);
    }

    public function test_el_seeder_demo_solo_siembra_con_la_bandera_y_sus_sellos_verifican(): void
    {
        $this->user(UserRole::ADMIN);
        $this->user(UserRole::TECNICO);
        $this->user(UserRole::MEDICO);
        $this->patient('Uno');
        $this->patient('Dos');

        config(['features.hemodialisis' => false]);
        $this->seed(\Database\Seeders\HemodialisisDemoSeeder::class);
        $this->assertSame(0, DialysisSchedule::count());

        config(['features.hemodialisis' => true]);
        $this->seed(\Database\Seeders\HemodialisisDemoSeeder::class);
        $this->assertSame(2, DialysisSchedule::count());
        $closed = HemodialysisNote::whereNotNull('physician_signed_at')->get();
        $this->assertNotEmpty($closed);
        foreach ($closed as $note) {
            $this->assertSame(SealVerifier::INTACT, app(SealVerifier::class)->verifyDocument($note)['status']);
        }

        // Idempotente: una segunda corrida no duplica.
        $this->seed(\Database\Seeders\HemodialisisDemoSeeder::class);
        $this->assertSame(2, DialysisSchedule::count());
    }

    // ── Terminología de los avisos de la Lista de trabajo (BM-18) ────────────────────────────

    public function test_avisos_de_la_lista_de_trabajo_hablan_de_sesiones(): void
    {
        $study = $this->scheduledStudy();
        $study->update(['status' => StudyStatus::EN_PROCESO]);
        $payload = [
            'patient_id' => $study->patient_id, 'payer_id' => $study->payer_id, 'doctor_id' => null, 'technician_id' => null, 'radiologist_id' => null,
            'study_date' => $study->study_date->format('Y-m-d H:i'), 'study_type_ids' => [$this->hdType->id], 'notes' => 'cambio',
        ];

        $this->actingAs($this->user(UserRole::RECEPCION))->put("/studies/{$study->id}", $payload)
            ->assertSessionHasErrors(['error' => 'La sesión ya está registrada o cobrada: solo el Administrador cambia las notas. '
                .'Puedes cambiar la enfermería y el médico de la sesión asignados.']);
        $this->actingAs($this->user(UserRole::ADMIN))->put("/studies/{$study->id}", $payload)
            ->assertSessionHas('success', 'Sesión actualizada correctamente.');

        $terms = \App\Support\Terms::overrides();
        $this->assertSame('Sesión guardada correctamente.', $terms['worklist.guardado_ok']);
        $this->assertSame('médico que refiere', $terms['worklist.doctor_envia_min']);
        $this->assertSame('sus sesiones', $terms['corte.sus_estudios']);
        $src = (string) file_get_contents(resource_path('js/Pages/Worklist.vue'));
        foreach (["'Estudio guardado correctamente.'", 'Cobro POS del estudio', 'a este estudio en base de datos.'] as $text) {
            $this->assertMatchesRegularExpression('/term\\(\'worklist\.[a-z_]+\', \'[^\']*'.preg_quote(trim($text, "'"), '/').'/', $src, $text);
        }
    }

    // ── Sin portal de pacientes (BM-20) ──────────────────────────────────────────────────────

    public function test_sin_portal_de_pacientes_ni_sobre_ni_cd(): void
    {
        $study = $this->scheduledStudy();
        $study->update(['status' => StudyStatus::APROBADO]);
        $admin = $this->user(UserRole::ADMIN);

        // El módulo PORTAL no existe en la instalación, aunque la unidad tenga todos (modules NULL).
        $this->assertNull($this->branch->fresh()->modules);
        $this->assertFalse($this->branch->hasModule(BranchModule::PORTAL));
        $this->assertNotContains('portal', $this->branch->enabledModules());
        $this->assertFalse($study->fresh()->portalEnabled());
        $this->assertSame(0, Study::portalVisible()->count());

        // La pantalla no ofrece el envío y el servidor niega sobre, CD, enlaces y correo al paciente.
        $this->actingAs($admin)->get('/main')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('hemodialysis', true)
                ->where('branchScope.branches.0.modules', fn ($m) => ! collect($m)->contains('portal')));
        $this->actingAs($admin)->get("/studies/{$study->id}/etiqueta-sobre.pdf")->assertNotFound();
        $this->actingAs($admin)->get("/studies/{$study->id}/caratula-cd.pdf")->assertNotFound();
        $this->actingAs($admin)->get("/studies/{$study->id}/enlaces")->assertNotFound();
        $this->actingAs($admin)->getJson(route('studies.result-link', $study->id))->assertStatus(422);
        $this->assertSame(0, ResultToken::count());

        // En un centro de imagen (la instancia principal) la misma unidad sí tiene portal.
        config(['features.hemodialisis' => false]);
        $this->assertTrue($this->branch->hasModule(BranchModule::PORTAL));
        $this->assertTrue($study->fresh()->portalEnabled());
        config(['features.hemodialisis' => true]);

        // Última defensa: el modelo no emite el enlace.
        $this->expectException(\DomainException::class);
        ResultToken::issueFor($study->fresh());
    }

    // ── Andamiaje ────────────────────────────────────────────────────────────────────────────

    private function user(UserRole $role): User
    {
        return User::create([
            'name' => 'Usuario '.$role->name,
            'email' => strtolower($role->name).uniqid().'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role->value,
            'branch_id' => $this->branch->id,
            'active' => true,
        ]);
    }

    private function patient(string $name = 'Paciente'): Patient
    {
        return Patient::create([
            'first_name' => $name, 'paternal_last_name' => 'Ficticio', 'birth_date' => '1970-01-01',
            'municipality' => 'NO ESPECIFICADO', 'phone_primary' => '5500000000',
        ]);
    }

    private function schedulePayload(Patient $patient, array $over = []): array
    {
        return [
            'patient_id' => $patient->id,
            'weekdays' => [1, 3, 5],
            'shift' => 1,
            'station_id' => $this->s1->id,
            'study_type_id' => $this->hdType->id,
            'payer_id' => $this->payer->id,
            'starts_on' => '2026-11-02',
            'ends_on' => '2026-11-15',
            ...$over,
        ];
    }

    private function singlePayload(Patient $patient, array $over = []): array
    {
        return [
            'patient_id' => $patient->id,
            'shift' => 1,
            'station_id' => $this->s1->id,
            'study_type_id' => $this->hdType->id,
            'payer_id' => $this->payer->id,
            'session_date' => '2026-11-02',
            ...$over,
        ];
    }

    private function scheduledStudy(): Study
    {
        $this->actingAs($this->user(UserRole::RECEPCION))
            ->post('/hemodialisis/sesiones', $this->singlePayload($this->patient(), ['session_date' => '2026-10-26']))
            ->assertSessionHasNoErrors();

        return DialysisSession::firstOrFail()->study;
    }

    /** Parte de enfermería completa y en rango. */
    private function nursing(): array
    {
        return [
            'access_type' => 'fav', 'access_site' => 'Antebrazo izquierdo', 'dry_weight_kg' => 70,
            'previous_post_weight_kg' => 70.1, 'pre_weight_kg' => 72.4, 'post_weight_kg' => 70.2,
            'prescribed_minutes' => 240, 'actual_minutes' => 235, 'qb_ml_min' => 350, 'qd_ml_min' => 500,
            'uf_goal_ml' => 2300, 'uf_real_ml' => 2200, 'dialysate_temp_c' => 36.5, 'conductivity_ms' => 14,
            'bicarbonate_mmol' => 32, 'filter' => 'Dializador ficticio 1.8', 'filter_reuse' => 0,
            'anticoagulation' => 'hnf', 'heparin_initial_ui' => 2000, 'heparin_maintenance_ui' => 1000, 'heparin_prestop_min' => 60,
            'pre_bp_sys' => 150, 'pre_bp_dia' => 90, 'pre_hr' => 80, 'post_bp_sys' => 130, 'post_bp_dia' => 80, 'post_hr' => 76,
            'started_at' => '07:40', 'ended_at' => '11:35',
            'intra_controls' => [['hora' => '09:00', 'ta_sys' => 135, 'ta_dia' => 85, 'fc' => 78, 'qb' => 350, 'pv' => 150]],
            'incidents' => ['calambres'], 'incident_notes' => 'Calambre en pierna derecha, cedió con disminución de UF.',
        ];
    }
}

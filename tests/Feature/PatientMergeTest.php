<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\ClinicalFile;
use App\Models\ClinicalNote;
use App\Models\Interpretation;
use App\Models\Modality;
use App\Models\PacsRelocation;
use App\Models\Patient;
use App\Models\PatientMerge;
use App\Models\PatientMergeItem;
use App\Models\PatientUser;
use App\Models\PatientUserLink;
use App\Models\Payer;
use App\Models\ResultToken;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use App\Models\UserPinnedPatient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\OpensResultPortal;
use Tests\TestCase;

/**
 * Unificación de expedientes duplicados: candidatos con puntaje, unificar = alias (nada se borra),
 * revertir con la lista exacta de lo movido, alias fuera de los buscadores, aviso de duplicado al
 * registrar y permisos (Recepción, Administrativo y Admin).
 */
class PatientMergeTest extends TestCase
{
    use OpensResultPortal;
    use RefreshDatabase;

    private Branch $branch;
    private Payer $payer;
    private StudyType $studyType;

    protected function setUp(): void
    {
        parent::setUp();

        $modality = Modality::create(['name' => 'Radiografía', 'code' => 'CR']);
        $this->studyType = StudyType::create(['modality_id' => $modality->id, 'name' => 'Tórax PA']);
        $this->branch = Branch::create(['name' => 'Sucursal Centro']);
        $this->payer = Payer::create(['name' => 'Público en General']);
    }

    // ── Candidatos ───────────────────────────────────────────────────────────

    public function test_los_candidatos_salen_con_su_puntaje_y_sus_razones(): void
    {
        $current = $this->patient(['first_name' => 'Ricardo', 'paternal_last_name' => 'Salinas', 'maternal_last_name' => 'Prado',
            'birth_date' => '1979-03-14', 'phone_primary' => '5550142233']);
        $permutado = $this->patient(['first_name' => 'Ricardo', 'paternal_last_name' => 'Prado', 'maternal_last_name' => 'Salinas',
            'birth_date' => '1979-03-14', 'phone_primary' => '555-014-2233']);
        $unDigito = $this->patient(['first_name' => 'Ricardo', 'paternal_last_name' => 'Salinas', 'maternal_last_name' => 'Prado',
            'birth_date' => '1979-03-14', 'phone_primary' => '5550142238']);
        $acentos = $this->patient(['first_name' => 'Ricárdo', 'paternal_last_name' => 'SALINAS', 'maternal_last_name' => 'Prádo',
            'birth_date' => '1980-01-01', 'phone_primary' => '5550000001']);
        $errorCaptura = $this->patient(['first_name' => 'Ricardo', 'paternal_last_name' => 'Salinaz', 'maternal_last_name' => 'Prado',
            'birth_date' => '1979-03-14', 'phone_primary' => '5550000002']);
        $soloFecha = $this->patient(['first_name' => 'Lucía', 'paternal_last_name' => 'Arreola', 'maternal_last_name' => 'Fuentes',
            'birth_date' => '1979-03-14', 'phone_primary' => '5550000003']);

        $res = $this->actingAs($this->user(UserRole::RECEPCION))
            ->getJson("/patients/{$current->id}/merge")
            ->assertOk()
            ->assertJsonPath('patient.id', $current->id);

        $byId = collect($res->json('candidates'))->keyBy('id');

        $this->assertFalse($byId->has($current->id), 'El expediente no es candidato de sí mismo.');
        $this->assertFalse($byId->has($soloFecha->id), 'Solo la fecha de nacimiento no alcanza el mínimo.');

        $this->assertSame(['nombre_permutado', 'fecha_nacimiento', 'telefono'], array_column($byId[$permutado->id]['reasons'], 'key'));
        $this->assertSame(90, $byId[$permutado->id]['score']);
        $this->assertSame('alto', $byId[$permutado->id]['level']);

        $this->assertSame(['nombre_igual', 'fecha_nacimiento', 'telefono_un_digito'], array_column($byId[$unDigito->id]['reasons'], 'key'));
        $this->assertSame(85, $byId[$unDigito->id]['score']);

        // Acentos y mayúsculas: lo encuentra la preselección portable (comodines) aunque cambie todo lo demás.
        $this->assertSame(['nombre_sin_acentos'], array_column($byId[$acentos->id]['reasons'], 'key'));
        $this->assertSame(40, $byId[$acentos->id]['score']);

        $this->assertSame(['error_captura_1', 'fecha_nacimiento'], array_column($byId[$errorCaptura->id]['reasons'], 'key'));
        $this->assertSame(60, $byId[$errorCaptura->id]['score']);

        // Cada razón trae su etiqueta y sus puntos; la lista viene ordenada por puntaje.
        $this->assertNotEmpty($byId[$permutado->id]['reasons'][0]['label']);
        $scores = array_column($res->json('candidates'), 'score');
        $this->assertSame($scores, collect($scores)->sortDesc()->values()->all());

        // La consulta de candidatos expone PHI de otros expedientes: queda en la bitácora.
        $this->assertDatabaseHas('audit_log', ['action' => 'PATIENT_MERGE_CANDIDATES', 'patient_id' => $current->id]);
    }

    // ── Unificar ─────────────────────────────────────────────────────────────

    public function test_unificar_mueve_todo_y_deja_alias_y_bitacora(): void
    {
        $recepcion = $this->user(UserRole::RECEPCION);
        $target = $this->patient(['first_name' => 'Adriana', 'paternal_last_name' => 'Villaseñor', 'phone_primary' => '5550187421']);
        $source = $this->patient(['first_name' => 'Adriana', 'paternal_last_name' => 'Villasenor', 'phone_primary' => '5550187427']);
        $targetStudy = $this->study($target);
        $fixture = $this->clinicalRecordsFor($source, $recepcion);

        $this->actingAs($recepcion)
            ->post("/patients/{$target->id}/merge", [
                'candidate_id' => $source->id,
                'keep' => 'current',
                'reason' => 'Registro duplicado en recepción, misma persona.',
            ])
            ->assertRedirect(route('expediente.show', $target->id));

        // Todo lo del alias está ahora en el expediente final.
        foreach ($fixture['studies'] as $study) {
            $this->assertSame($target->id, $study->fresh()->patient_id);
        }
        $this->assertSame($target->id, $targetStudy->fresh()->patient_id);
        $this->assertSame($target->id, $fixture['note']->fresh()->patient_id);
        $this->assertSame($target->id, $fixture['file']->fresh()->patient_id);
        $this->assertSame($target->id, (int) DB::table('patient_allergies')->where('id', $fixture['allergy'])->value('patient_id'));
        $this->assertSame($target->id, $fixture['link']->fresh()->patient_id);
        $this->assertSame($target->id, $fixture['pin']->fresh()->patient_id);

        // NOM-004: la nota finalizada solo cambió de expediente (ni contenido ni updated_at).
        $note = $fixture['note']->fresh();
        $this->assertSame('Nota finalizada del expediente duplicado.', $note->content);
        $this->assertNotNull($note->finalized_at);
        $this->assertTrue($note->updated_at->equalTo($fixture['note']->updated_at));

        // Alias, no borrado.
        $this->assertNotNull(Patient::find($source->id));
        $merge = PatientMerge::sole();
        $this->assertTrue($merge->is_active);
        $this->assertSame($source->id, $merge->source_patient_id);
        $this->assertSame($target->id, $merge->target_patient_id);
        $this->assertSame($recepcion->id, $merge->merged_by);
        $this->assertSame('Registro duplicado en recepción, misma persona.', $merge->reason);
        $this->assertSame('Adriana Villasenor', $merge->source_snapshot['full_name']);
        $this->assertTrue($source->fresh()->isAlias());
        $this->assertSame($target->id, Patient::currentIdFor($source->id));
        $this->assertFalse(Patient::vigentes()->whereKey($source->id)->exists());

        // Lista exacta de lo movido (directo) y de lo que viaja con los estudios.
        $direct = $merge->items()->where('mode', PatientMergeItem::DIRECT)->get()->groupBy('table_name');
        $this->assertEqualsCanonicalizing(collect($fixture['studies'])->pluck('id')->all(), $direct['studies']->pluck('record_id')->all());
        $this->assertSame([$fixture['note']->id], $direct['clinical_notes']->pluck('record_id')->all());
        $this->assertSame([$fixture['link']->id], $direct['patient_user_links']->pluck('record_id')->all());
        $derived = $merge->items()->where('mode', PatientMergeItem::DERIVED)->get()->groupBy('table_name');
        $this->assertSame([$fixture['interpretation']->id], $derived['interpretations']->pluck('record_id')->all());
        $this->assertSame([$fixture['payment']], $derived['payments']->pluck('record_id')->all());
        $this->assertSame([$fixture['token']->id], $derived['result_tokens']->pluck('record_id')->all());
        $this->assertSame(1, $merge->summary['clinical_notes']['moved']);

        // PACS: no se toca; el estudio con UID entra a la cola, pendiente y con su UID intacto.
        $relocation = PacsRelocation::sole();
        $this->assertSame(PacsRelocation::PENDING, $relocation->status);
        $this->assertSame('1.2.826.0.1.3680043.8.498.1', $relocation->study_instance_uid);
        $this->assertSame('1.2.826.0.1.3680043.8.498.1', $fixture['studies'][0]->fresh()->pacs_study_uid);

        // Bitácora en ambos expedientes.
        $this->assertDatabaseHas('audit_log', ['action' => 'PATIENT_MERGE', 'patient_id' => $target->id, 'user_id' => $recepcion->id, 'model_id' => $merge->id]);
        $this->assertDatabaseHas('audit_log', ['action' => 'PATIENT_MERGED_AS_ALIAS', 'patient_id' => $source->id]);

        // El expediente final muestra la unificación en su historial.
        $this->get("/patients/{$target->id}/expediente")->assertInertia(fn (Assert $page) => $page
            ->component('Expediente')
            ->where('canMerge', true)
            ->where('merges.0.source.id', $source->id)
            ->where('merges.0.is_active', true)
            ->where('merges.0.pacs.0.status', 'pendiente'));
    }

    public function test_conservar_el_candidato_invierte_el_sentido(): void
    {
        $current = $this->patient(['first_name' => 'Gizela', 'paternal_last_name' => 'Montoya']);
        $candidate = $this->patient(['first_name' => 'Gisela', 'paternal_last_name' => 'Montoya']);
        $study = $this->study($current);

        $this->actingAs($this->user(UserRole::ADMINISTRATIVO))
            ->post("/patients/{$current->id}/merge", [
                'candidate_id' => $candidate->id,
                'keep' => 'candidate',
                'reason' => 'El expediente correcto es el más antiguo.',
            ])
            ->assertRedirect(route('expediente.show', $candidate->id));

        $this->assertSame($candidate->id, $study->fresh()->patient_id);
        $this->assertSame($current->id, PatientMerge::sole()->source_patient_id);
    }

    // ── Revertir ─────────────────────────────────────────────────────────────

    public function test_revertir_regresa_exactamente_lo_movido(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        $target = $this->patient(['first_name' => 'Octavio', 'paternal_last_name' => 'Reyna']);
        $source = $this->patient(['first_name' => 'Octavio', 'paternal_last_name' => 'Reina']);
        $targetStudy = $this->study($target);
        $fixture = $this->clinicalRecordsFor($source, $admin);

        // El usuario ya seguía a ambos: el pin del alias choca con el del final y se queda en el alias.
        UserPinnedPatient::create(['user_id' => $fixture['pin']->user_id, 'patient_id' => $target->id]);

        $this->actingAs($admin)->post("/patients/{$target->id}/merge", [
            'candidate_id' => $source->id, 'keep' => 'current', 'reason' => 'Duplicado por error de captura.',
        ])->assertRedirect();
        $merge = PatientMerge::sole();
        $this->assertSame($source->id, $fixture['pin']->fresh()->patient_id, 'Choque de unicidad: el pin se queda en el alias.');
        $this->assertSame(1, $merge->items()->where('mode', PatientMergeItem::SKIPPED)->where('table_name', 'user_pinned_patients')->count());

        // Después de unificar llega un estudio nuevo al expediente final: no es parte de lo movido.
        $postMergeStudy = $this->study($target);

        $this->actingAs($admin)
            ->post("/patient-merges/{$merge->id}/revert", ['reason' => 'Eran dos personas distintas.'])
            ->assertRedirect(route('expediente.show', $target->id));

        foreach ($fixture['studies'] as $study) {
            $this->assertSame($source->id, $study->fresh()->patient_id);
        }
        $this->assertSame($source->id, $fixture['note']->fresh()->patient_id);
        $this->assertSame($source->id, $fixture['file']->fresh()->patient_id);
        $this->assertSame($source->id, (int) DB::table('patient_allergies')->where('id', $fixture['allergy'])->value('patient_id'));
        $this->assertSame($source->id, $fixture['link']->fresh()->patient_id);
        $this->assertSame($source->id, $fixture['pin']->fresh()->patient_id);
        // Lo que no se movió no se toca.
        $this->assertSame($target->id, $targetStudy->fresh()->patient_id);
        $this->assertSame($target->id, $postMergeStudy->fresh()->patient_id);

        // El alias se reactiva como expediente; la unificación queda revertida (NULL), no borrada.
        $merge->refresh();
        $this->assertNull($merge->getRawOriginal('is_active'));
        $this->assertNotNull($merge->reverted_at);
        $this->assertSame($admin->id, $merge->reverted_by);
        $this->assertSame('Eran dos personas distintas.', $merge->revert_reason);
        $this->assertFalse($source->fresh()->isAlias());
        $this->assertTrue(Patient::vigentes()->whereKey($source->id)->exists());
        $this->assertSame(0, $merge->items()->where('mode', PatientMergeItem::DIRECT)->whereNull('reverted_at')->count());

        // PACS: lo que seguía pendiente se cancela (no se borra).
        $this->assertSame(PacsRelocation::CANCELLED, PacsRelocation::sole()->status);

        $this->assertSame(2, AuditLog::where('action', 'PATIENT_MERGE_REVERT')->count());

        // Revertir dos veces se rechaza.
        $this->actingAs($admin)
            ->post("/patient-merges/{$merge->id}/revert", ['reason' => 'Segundo intento de revertir.'])
            ->assertSessionHasErrors('reason');

        // Se puede volver a unificar después de revertir (el unique admite varios NULL).
        $this->actingAs($admin)->post("/patients/{$target->id}/merge", [
            'candidate_id' => $source->id, 'keep' => 'current', 'reason' => 'Ahora sí: misma persona confirmada.',
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, PatientMerge::count());
    }

    public function test_revertir_exige_motivo_y_orden_inverso_en_cadenas(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        [$a, $b, $c] = [$this->patient(['first_name' => 'Ana']), $this->patient(['first_name' => 'Anna']), $this->patient(['first_name' => 'Anita'])];

        $this->actingAs($admin)->post("/patients/{$b->id}/merge", ['candidate_id' => $a->id, 'keep' => 'current', 'reason' => 'A es duplicado de B.']);
        $this->actingAs($admin)->post("/patients/{$c->id}/merge", ['candidate_id' => $b->id, 'keep' => 'current', 'reason' => 'B es duplicado de C.']);
        $this->assertSame($c->id, Patient::currentIdFor($a->id));

        $first = PatientMerge::where('source_patient_id', $a->id)->sole();
        $this->actingAs($admin)->post("/patient-merges/{$first->id}/revert", ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($admin)->post("/patient-merges/{$first->id}/revert", ['reason' => 'Revertir fuera de orden.'])->assertSessionHasErrors('reason');
        $this->assertTrue($first->fresh()->is_active);
    }

    // ── Buscadores y portal ──────────────────────────────────────────────────

    public function test_los_alias_no_salen_en_los_buscadores_y_el_numero_viejo_lleva_al_vigente(): void
    {
        $recepcion = $this->user(UserRole::RECEPCION);
        $target = $this->patient(['first_name' => 'Martín', 'paternal_last_name' => 'Ibáñez', 'maternal_last_name' => 'Cervantes']);
        $source = $this->patient(['first_name' => 'Martin', 'paternal_last_name' => 'Ibáñez', 'maternal_last_name' => 'Cervantes']);
        $study = $this->study($source);
        $token = ResultToken::issueFor($study);

        $this->actingAs($recepcion)->post("/patients/{$target->id}/merge", [
            'candidate_id' => $source->id, 'keep' => 'current', 'reason' => 'Acento faltante en el registro.',
        ])->assertSessionHasNoErrors();

        // Listado y búsqueda de Pacientes.
        $this->get('/patients')->assertInertia(fn (Assert $page) => $page
            ->where('patients.data', fn ($rows) => collect($rows)->pluck('id')->doesntContain($source->id)
                && collect($rows)->pluck('id')->contains($target->id)));
        $this->get('/patients?search=Cervantes')->assertInertia(fn (Assert $page) => $page
            ->where('patients.data', fn ($rows) => collect($rows)->pluck('id')->all() === [$target->id]));

        // Por número viejo: se indica el vigente.
        $this->get('/patients?search=%23'.$source->id)->assertInertia(fn (Assert $page) => $page
            ->where('numberMatch.searched_id', $source->id)
            ->where('numberMatch.via_alias', true)
            ->where('numberMatch.patient.id', $target->id));

        // Autocomplete (lista de trabajo, agenda, interpretaciones).
        $ids = collect($this->getJson('/patients/autocomplete?q=Cervantes')->assertOk()->json())->pluck('id');
        $this->assertFalse($ids->contains($source->id));
        $this->assertTrue($ids->contains($target->id));
        $this->assertSame($target->id, $this->getJson('/patients/autocomplete?q=%23'.$source->id)->json('0.id'));

        // El expediente viejo abre el vigente.
        $this->get("/patients/{$source->id}/expediente")
            ->assertRedirect(route('expediente.show', ['id' => $target->id, 'alias' => $source->id]));
        $this->get(route('expediente.show', ['id' => $target->id, 'alias' => $source->id]))
            ->assertInertia(fn (Assert $page) => $page->where('patient.id', $target->id)->where('aliasNotice', $source->id));
        // Un número cualquiera en la URL no fabrica el aviso.
        $this->get(route('expediente.show', ['id' => $target->id, 'alias' => 999]))
            ->assertInertia(fn (Assert $page) => $page->where('aliasNotice', null));

        // Aviso de duplicado al registrar: el alias tampoco se propone.
        $candidates = collect($this->postJson('/patients/duplicates', [
            'first_name' => 'Martin', 'paternal_last_name' => 'Ibanez', 'maternal_last_name' => 'Cervantes',
        ])->json('candidates'))->pluck('id');
        $this->assertSame([$target->id], $candidates->all());

        // Portal: el token del estudio viejo y una sesión abierta con el número viejo llevan al vigente.
        $this->post('/logout');
        $this->get("/resultados/ver/{$token->plainToken()}")
            ->assertRedirect(route('results.verify'))
            ->assertSessionHas('pending_patient_id', $target->id);

        $this->withSession([...$this->portalSessionFor($study->fresh(), $token), 'patient_auth_id' => $source->id])
            ->get('/resultados/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('patient.id', $target->id)
                ->where('study.id', $study->id));
    }

    public function test_el_portal_del_paciente_con_vinculo_al_expediente_viejo_ve_el_vigente(): void
    {
        $target = $this->patient(['first_name' => 'Gisela']);
        $source = $this->patient(['first_name' => 'Gizela']);
        $account = PatientUser::create(['name' => 'Cuenta demo']);
        // Vínculo a los dos: el del alias choca con el del final al unificar y se queda en el alias.
        foreach ([$source, $target] as $p) {
            PatientUserLink::create(['patient_user_id' => $account->id, 'patient_id' => $p->id, 'relationship' => 'self', 'consent_at' => now()]);
        }

        app(\App\Domain\Patients\Services\PatientMergeService::class)
            ->merge($source, $target, $this->user(UserRole::ADMIN), 'Duplicado en el portal.');

        $this->assertSame([$target->id], $account->fresh()->accessiblePatientIds());
    }

    // ── Aviso de duplicado al registrar ──────────────────────────────────────

    public function test_el_aviso_de_duplicado_aparece_al_registrar(): void
    {
        $recepcion = $this->user(UserRole::RECEPCION);
        $existing = $this->patient(['first_name' => 'Ricardo', 'paternal_last_name' => 'Salinas', 'maternal_last_name' => 'Prado',
            'birth_date' => '1979-03-14', 'phone_primary' => '5550142233']);
        $form = [
            'first_name' => 'Ricardo', 'paternal_last_name' => 'Prado', 'maternal_last_name' => 'Salinas', 'gender' => 'M',
            'birth_date' => '1979-03-14', 'state' => 'NO ESPECIFICADO', 'municipality' => 'NO ESPECIFICADO',
            'phone_primary' => '5550142233',
        ];

        // Antes de guardar, el servidor propone candidatos con la misma lógica.
        $this->actingAs($recepcion)->postJson('/patients/duplicates', $form)
            ->assertOk()
            ->assertJsonPath('high', 75)
            ->assertJsonPath('candidates.0.id', $existing->id)
            ->assertJsonPath('candidates.0.level', 'alto');

        // Puntaje alto sin confirmar: el alta se rechaza.
        $this->post('/patients', $form)->assertSessionHasErrors('duplicate_confirmed');
        $this->assertSame(1, Patient::count());

        // Confirmado: se registra y queda la constancia en la bitácora.
        $this->post('/patients', $form + ['duplicate_confirmed' => true])->assertSessionHasNoErrors();
        $created = Patient::where('paternal_last_name', 'Prado')->sole();
        $this->assertDatabaseHas('audit_log', ['action' => 'PATIENT_DUPLICATE_OVERRIDE', 'patient_id' => $created->id]);

        // Alta rápida de la Agenda: misma regla.
        $quick = ['first_name' => 'Ricardo', 'paternal_last_name' => 'Salinas', 'maternal_last_name' => 'Prado',
            'phone_primary' => '5550142233', 'birth_date' => '1979-03-14'];
        $this->postJson('/patients/quick', $quick)->assertStatus(422)->assertJsonValidationErrors('duplicate_confirmed');
        $this->postJson('/patients/quick', $quick + ['duplicate_confirmed' => true])->assertCreated();

        // Sin parecido no hay aviso ni confirmación.
        $this->postJson('/patients/duplicates', ['first_name' => 'Tomás', 'paternal_last_name' => 'Aguilar', 'birth_date' => '2001-02-03'])
            ->assertOk()->assertJsonCount(0, 'candidates');
        $this->post('/patients', ['first_name' => 'Tomás', 'paternal_last_name' => 'Aguilar', 'gender' => 'M', 'birth_date' => '2001-02-03',
            'state' => 'X', 'municipality' => 'Y', 'phone_primary' => '5550999999'])->assertSessionHasNoErrors();
    }

    // ── Permisos y reglas ────────────────────────────────────────────────────

    public function test_un_rol_sin_permiso_recibe_403(): void
    {
        $target = $this->patient(['first_name' => 'Ana']);
        $source = $this->patient(['first_name' => 'Anna']);
        $merge = app(\App\Domain\Patients\Services\PatientMergeService::class)
            ->merge($source, $target, $this->user(UserRole::ADMIN), 'Duplicado para la prueba de permisos.');
        $other = $this->patient(['first_name' => 'Annie']);

        foreach ([UserRole::MEDICO, UserRole::TECNICO, UserRole::CAPTURISTA, UserRole::RADIOLOGO_RESIDENTE, UserRole::DEPENDENCIA] as $role) {
            $user = $this->user($role);
            $this->actingAs($user)->getJson("/patients/{$target->id}/merge")->assertForbidden();
            $this->actingAs($user)->getJson("/patients/{$target->id}/merge/{$other->id}/preview")->assertForbidden();
            $this->actingAs($user)->post("/patients/{$target->id}/merge", [
                'candidate_id' => $other->id, 'keep' => 'current', 'reason' => 'Intento sin permiso.',
            ])->assertForbidden();
            $this->actingAs($user)->post("/patient-merges/{$merge->id}/revert", ['reason' => 'Intento sin permiso.'])->assertForbidden();
        }

        $this->assertTrue($merge->fresh()->is_active);
        $this->assertSame(1, PatientMerge::count());

        // Los que sí pueden: Recepción, Administrativo y Admin (y ven el botón).
        foreach ([UserRole::RECEPCION, UserRole::ADMINISTRATIVO, UserRole::ADMIN] as $role) {
            $this->actingAs($this->user($role))->getJson("/patients/{$target->id}/merge")->assertOk();
        }
        $this->actingAs($this->user(UserRole::CAPTURISTA))->get("/patients/{$target->id}/expediente")
            ->assertInertia(fn (Assert $page) => $page->where('canMerge', false));
    }

    public function test_unificar_consigo_mismo_o_con_un_alias_se_rechaza(): void
    {
        $recepcion = $this->user(UserRole::RECEPCION);
        $target = $this->patient(['first_name' => 'Ana']);
        $alias = $this->patient(['first_name' => 'Anna']);
        $third = $this->patient(['first_name' => 'Annie']);
        app(\App\Domain\Patients\Services\PatientMergeService::class)
            ->merge($alias, $target, $this->user(UserRole::ADMIN), 'Alias previo para la prueba.');

        $reason = 'Intento que debe rechazarse.';
        $this->actingAs($recepcion)
            ->post("/patients/{$third->id}/merge", ['candidate_id' => $third->id, 'keep' => 'current', 'reason' => $reason])
            ->assertSessionHasErrors('candidate_id');
        $this->post("/patients/{$third->id}/merge", ['candidate_id' => $alias->id, 'keep' => 'current', 'reason' => $reason])
            ->assertSessionHasErrors('candidate_id');
        $this->post("/patients/{$third->id}/merge", ['candidate_id' => $alias->id, 'keep' => 'candidate', 'reason' => $reason])
            ->assertSessionHasErrors('candidate_id');
        $this->post("/patients/{$alias->id}/merge", ['candidate_id' => $third->id, 'keep' => 'current', 'reason' => $reason])
            ->assertSessionHasErrors('candidate_id');
        // Motivo obligatorio.
        $this->post("/patients/{$third->id}/merge", ['candidate_id' => $target->id, 'keep' => 'current', 'reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->getJson("/patients/{$alias->id}/merge")->assertStatus(422);
        $this->getJson("/patients/{$third->id}/merge/{$alias->id}/preview")->assertStatus(422);

        $this->assertSame(1, PatientMerge::count());
        $this->assertSame($third->id, Patient::currentIdFor($third->id));
    }

    // ── Datos demo ───────────────────────────────────────────────────────────

    public function test_el_seeder_demo_deja_pares_por_unificar_y_uno_unificado_idempotente(): void
    {
        User::create(['name' => 'Admin demo', 'email' => 'admin.demo@ejemplo.test', 'password' => bcrypt('x'),
            'role' => UserRole::ADMIN->value, 'branch_id' => $this->branch->id])->forceFill(['is_demo' => true])->save();

        $this->seed(\Database\Seeders\DemoDuplicatePatientsSeeder::class);
        $this->seed(\Database\Seeders\DemoDuplicatePatientsSeeder::class);

        $this->assertSame(10, Patient::count());
        $merge = PatientMerge::sole();
        $this->assertTrue($merge->is_active);
        $this->assertSame(1, $merge->pacsRelocations()->count());

        // Cada par por unificar se propone con su razón característica.
        $finder = app(\App\Domain\Patients\Services\DuplicateFinder::class);
        $expected = [
            'r.prado.salinas@ejemplo.test' => 'nombre_permutado',
            'adri.vq@ejemplo.test' => 'telefono_un_digito',
            'mibanez.c@ejemplo.test' => 'nombre_sin_acentos',
            'gmontoya.r@ejemplo.test' => 'error_captura_1',
        ];
        foreach ($expected as $email => $reason) {
            $dup = Patient::where('email', $email)->sole();
            $top = $finder->findForPatient($dup)->first();
            $this->assertNotNull($top, "Sin candidato para {$email}");
            $this->assertContains($reason, array_column($top['reasons'], 'key'), $email);
        }
    }

    // ── Ayudantes ────────────────────────────────────────────────────────────

    private function user(UserRole $role): User
    {
        return User::create([
            'name' => 'Usuario '.$role->name,
            'email' => strtolower($role->name).'.'.Str::random(6).'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role->value,
            'branch_id' => $this->branch->id,
        ]);
    }

    private function patient(array $attrs = []): Patient
    {
        return Patient::create($attrs + [
            'first_name' => 'Paciente',
            'paternal_last_name' => 'Prueba',
            'maternal_last_name' => null,
            'gender' => 'F',
            'birth_date' => '1990-05-05',
            'state' => 'NO ESPECIFICADO',
            'municipality' => 'NO ESPECIFICADO',
            'phone_primary' => '5550000000',
        ]);
    }

    private function study(Patient $patient, array $attrs = []): Study
    {
        $study = Study::create($attrs + [
            'patient_id' => $patient->id,
            'branch_id' => $this->branch->id,
            'payer_id' => $this->payer->id,
            'study_date' => now(),
            'status' => StudyStatus::EN_PROCESO,
        ]);
        $study->studyTypes()->attach($this->studyType->id);

        return $study;
    }

    /** Estudio con DICOM + interpretación + pago + token, cita, nota finalizada, adjunto, alergia, portal y pin. */
    private function clinicalRecordsFor(Patient $patient, User $staff): array
    {
        $study = $this->study($patient, ['pacs_study_uid' => '1.2.826.0.1.3680043.8.498.1', 'status' => StudyStatus::ENTREGADO]);
        $appointment = $this->study($patient, ['status' => StudyStatus::AGENDADO, 'study_date' => now()->addDays(3)]);

        $interpretation = Interpretation::create([
            'study_id' => $study->id, 'study_type_id' => $this->studyType->id, 'user_id' => $staff->id,
            'text' => 'Sin alteraciones.', 'is_current' => true, 'version' => 1, 'status' => StudyStatus::APROBADO->value,
            'approved_at' => now(),
        ]);
        $paymentId = DB::table('payments')->insertGetId([
            'branch_id' => $this->branch->id, 'collected_by' => $staff->id, 'payment_method' => 'efectivo',
            'subtotal' => 100, 'tax' => 16, 'total' => 116, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('payment_study')->insert(['payment_id' => $paymentId, 'study_id' => $study->id]);
        $token = ResultToken::issueFor($study);

        // Nota finalizada hace días: su updated_at no debe cambiar al moverla.
        Carbon::setTestNow(now()->subDays(5));
        $note = ClinicalNote::create([
            'patient_id' => $patient->id, 'study_id' => $study->id, 'user_id' => $staff->id, 'type' => 'evolucion',
            'content' => 'Nota finalizada del expediente duplicado.', 'note_group' => (string) Str::uuid(),
            'is_current' => true, 'version' => 1, 'finalized_at' => now(),
        ]);
        Carbon::setTestNow();

        $file = ClinicalFile::create([
            'patient_id' => $patient->id, 'uploaded_by' => $staff->id, 'kind' => 'laboratorio',
            'title' => 'Biometría', 'file_path' => 'clinical/demo.pdf', 'mime' => 'application/pdf', 'size' => 1024,
        ]);
        $allergy = DB::table('patient_allergies')->insertGetId([
            'patient_id' => $patient->id, 'substance' => 'Medio de contraste yodado', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $account = PatientUser::create(['name' => 'Cuenta del paciente']);
        $link = PatientUserLink::create(['patient_user_id' => $account->id, 'patient_id' => $patient->id, 'relationship' => 'self', 'consent_at' => now()]);
        $pin = UserPinnedPatient::create(['user_id' => $this->user(UserRole::MEDICO)->id, 'patient_id' => $patient->id]);

        return [
            'studies' => [$study, $appointment],
            'interpretation' => $interpretation,
            'payment' => $paymentId,
            'token' => $token,
            'note' => $note,
            'file' => $file,
            'allergy' => $allergy,
            'link' => $link,
            'pin' => $pin,
        ];
    }
}

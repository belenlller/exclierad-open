<?php

namespace Tests\Feature;

use App\Domain\Patients\Services\PatientMergeService;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\ClinicalNote;
use App\Models\DocumentSeal;
use App\Models\Interpretation;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\PatientMerge;
use App\Models\Payer;
use App\Models\Prescription;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use App\Services\DocumentSealService;
use App\Services\SealVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * NOM-004: el sello de un documento finalizado ata el documento al paciente con el que se firmó
 * (`patient_id` en el payload). Unificar expedientes reasigna ese `patient_id` con rastro legítimo;
 * la verificación lo reconoce ("íntegro · reasignado del expediente X por la unificación #N") sin
 * re-sellar ni editar nada, y un cambio de contenido sigue saliendo como alterado.
 */
class SealVerificationAfterMergeTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private Payer $payer;
    private StudyType $studyType;
    private User $doctor;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $modality = Modality::create(['name' => 'Ultrasonido', 'code' => 'US']);
        $this->studyType = StudyType::create(['modality_id' => $modality->id, 'name' => 'US de mama']);
        $this->branch = Branch::create(['name' => 'Sucursal Centro']);
        $this->payer = Payer::create(['name' => 'Público en General']);
        $this->doctor = $this->user(UserRole::MEDICO);
        $this->admin = $this->user(UserRole::ADMIN);
    }

    public function test_nota_finalizada_y_movida_por_unificacion_verifica_integra_y_reasignada(): void
    {
        [$source, $target] = [$this->patient('Gizela'), $this->patient('Gisela')];
        $note = $this->finalizedNoteVia($source);
        $verifier = app(SealVerifier::class);

        $this->assertSame(SealVerifier::INTACT, $verifier->verifyDocument($note)['status'], 'Precondición: recién firmada verifica.');
        $this->assertNull($verifier->verifyDocument($note)['reassigned']);

        $merge = $this->merge($source, $target);
        $moved = $note->fresh();
        $this->assertSame($target->id, $moved->patient_id);

        // La comparación cruda (sin rastro) da falso: justo el problema que resuelve el verificador.
        $this->assertFalse(app(DocumentSealService::class)->verify($moved, $verifier->payloadFor($moved)));

        $check = $verifier->verifyDocument($moved);
        $this->assertSame(SealVerifier::INTACT, $check['status']);
        $this->assertTrue($check['intact']);
        $this->assertSame('unificacion', $check['reassigned']['kind']);
        $this->assertSame($source->id, $check['reassigned']['signed_patient_id']);
        $this->assertSame([$merge->id], $check['reassigned']['merge_ids']);
        $this->assertSame("Íntegro · reasignado del expediente #{$source->id} por la unificación #{$merge->id}", $check['label']);

        // Nunca se re-sella ni se edita: sigue habiendo un solo sello y el contenido es el firmado.
        $this->assertSame(1, DocumentSeal::where('sealable_type', ClinicalNote::class)->where('sealable_id', $note->id)->count());
        $this->assertSame($note->content, $moved->content);

        // La UI del expediente final lo muestra.
        $this->actingAs($this->admin)->get("/patients/{$target->id}/expediente")->assertInertia(fn (Assert $page) => $page
            ->where("noteSeals.{$note->id}.intact", true)
            ->where("noteSeals.{$note->id}.reassigned.signed_patient_id", $source->id));
    }

    public function test_al_revertir_la_unificacion_la_nota_verifica_normal(): void
    {
        [$source, $target] = [$this->patient('Gizela'), $this->patient('Gisela')];
        $note = $this->finalizedNoteVia($source);
        $merge = $this->merge($source, $target);

        app(PatientMergeService::class)->revert($merge, $this->admin, 'Eran dos personas distintas.');

        $back = $note->fresh();
        $this->assertSame($source->id, $back->patient_id);
        $check = app(SealVerifier::class)->verifyDocument($back);
        $this->assertSame(SealVerifier::INTACT, $check['status']);
        $this->assertNull($check['reassigned'], 'De vuelta en su expediente: verificación normal, sin nota de reasignación.');
        $this->assertSame('Íntegro', $check['label']);
    }

    public function test_contenido_alterado_a_mano_verifica_alterado_con_o_sin_unificacion(): void
    {
        $verifier = app(SealVerifier::class);

        // Sin unificación.
        $plain = $this->finalizedNoteVia($this->patient('Lucía'));
        DB::table('clinical_notes')->where('id', $plain->id)->update(['content' => 'Texto cambiado directo en la base.']);
        $this->assertSame(SealVerifier::ALTERED, $verifier->verifyDocument($plain->fresh())['status']);
        $this->assertFalse($verifier->verifyDocument($plain->fresh())['intact']);

        // Con unificación: el rastro legítimo no tapa un cambio de contenido.
        [$source, $target] = [$this->patient('Gizela'), $this->patient('Gisela')];
        $moved = $this->finalizedNoteVia($source);
        $this->merge($source, $target);
        DB::table('clinical_notes')->where('id', $moved->id)->update(['content' => 'Alterado después de unificar.']);
        $check = $verifier->verifyDocument($moved->fresh());
        $this->assertSame(SealVerifier::ALTERED, $check['status']);
        $this->assertNull($check['reassigned']);

        // Tampoco vale cambiar el patient_id a mano (sin unificación que lo respalde).
        $hand = $this->finalizedNoteVia($this->patient('Tomás'));
        DB::table('clinical_notes')->where('id', $hand->id)->update(['patient_id' => $this->patient('Otro')->id]);
        $this->assertSame(SealVerifier::ALTERED, $verifier->verifyDocument($hand->fresh())['status']);

        $this->actingAs($this->admin)->get("/patients/{$target->id}/expediente")->assertInertia(fn (Assert $page) => $page
            ->where("noteSeals.{$moved->id}.intact", false));
    }

    public function test_receta_finalizada_movida_por_unificacion_verifica_integra_y_alterada_si_se_toca(): void
    {
        [$source, $target] = [$this->patient('Gizela'), $this->patient('Gisela')];
        $rx = $this->finalizedPrescriptionVia($source);
        $verifier = app(SealVerifier::class);
        $this->assertSame(SealVerifier::INTACT, $verifier->verifyDocument($rx)['status'], 'Precondición: la receta firmada verifica.');

        $merge = $this->merge($source, $target);
        $check = $verifier->verifyDocument($rx->fresh());
        $this->assertSame($target->id, $rx->fresh()->patient_id);
        $this->assertSame(SealVerifier::INTACT, $check['status']);
        $this->assertSame("Íntegro · reasignado del expediente #{$source->id} por la unificación #{$merge->id}", $check['label']);

        DB::table('prescriptions')->where('id', $rx->id)->update(['indications' => 'Doble dosis (cambio a mano).']);
        $this->assertSame(SealVerifier::ALTERED, $verifier->verifyDocument($rx->fresh())['status']);
    }

    public function test_cadena_de_unificaciones_y_firma_en_el_expediente_final_antes_de_revertir(): void
    {
        $verifier = app(SealVerifier::class);
        [$a, $b, $c] = [$this->patient('Ana'), $this->patient('Anna'), $this->patient('Anita')];

        // Cadena A → B → C: se verifica contra A y se nombran las dos unificaciones.
        $note = $this->finalizedNoteVia($a);
        $m1 = $this->merge($a, $b);
        $m2 = $this->merge($b, $c);
        $check = $verifier->verifyDocument($note->fresh());
        $this->assertSame($c->id, $note->fresh()->patient_id);
        $this->assertSame(SealVerifier::INTACT, $check['status']);
        $this->assertSame([$m1->id, $m2->id], $check['reassigned']['merge_ids']);
        $this->assertSame($a->id, $check['reassigned']['signed_patient_id']);

        // Un borrador que se movió por unificación y se firmó en el expediente final: al revertir regresa
        // a su expediente, pero se firmó en el otro. Sigue íntegro y el resultado lo explica.
        [$source, $target] = [$this->patient('Martin'), $this->patient('Martín')];
        $draft = ClinicalNote::create([
            'patient_id' => $source->id, 'user_id' => $this->doctor->id, 'type' => 'evolucion',
            'content' => 'Borrador escrito antes de unificar.', 'note_group' => (string) Str::uuid(), 'is_current' => true, 'version' => 1,
        ]);
        $merge = $this->merge($source, $target);
        $this->actingAs($this->doctor)->post("/clinical-notes/{$draft->id}/finalize")->assertSessionHasNoErrors();
        $this->assertSame(SealVerifier::INTACT, $verifier->verifyDocument($draft->fresh())['status']);
        $this->assertNull($verifier->verifyDocument($draft->fresh())['reassigned'], 'Firmada en el expediente donde está.');

        app(PatientMergeService::class)->revert($merge, $this->admin, 'Eran dos personas distintas.');
        $check = $verifier->verifyDocument($draft->fresh());
        $this->assertSame($source->id, $draft->fresh()->patient_id);
        $this->assertSame(SealVerifier::INTACT, $check['status']);
        $this->assertSame('reversion', $check['reassigned']['kind']);
        $this->assertSame($target->id, $check['reassigned']['signed_patient_id']);
    }

    public function test_documentos_sin_patient_id_en_el_sello_no_cambian_al_unificar(): void
    {
        [$source, $target] = [$this->patient('Gizela'), $this->patient('Gisela')];
        $study = $this->study($source);
        $interpretation = Interpretation::create([
            'study_id' => $study->id, 'study_type_id' => $this->studyType->id, 'user_id' => $this->doctor->id,
            'text' => 'Sin lesiones sospechosas.', 'is_current' => true, 'version' => 1,
            'status' => StudyStatus::APROBADO->value, 'approved_at' => now(), 'approved_by' => $this->doctor->id,
        ]);
        $this->actingAs($this->doctor);
        app(DocumentSealService::class)->seal($interpretation, app(SealVerifier::class)->payloadFor($interpretation));

        $this->merge($source, $target);
        $check = app(SealVerifier::class)->verifyDocument($interpretation->fresh());
        $this->assertSame(SealVerifier::INTACT, $check['status']);
        $this->assertNull($check['reassigned']);

        // Un documento sin sello lo dice, no se inventa un estado.
        $unsealed = ClinicalNote::create([
            'patient_id' => $target->id, 'user_id' => $this->doctor->id, 'type' => 'evolucion',
            'content' => 'Borrador.', 'note_group' => (string) Str::uuid(), 'is_current' => true, 'version' => 1,
        ]);
        $this->assertSame(SealVerifier::UNSEALED, app(SealVerifier::class)->verifyDocument($unsealed)['status']);
        $this->assertNull(app(SealVerifier::class)->verifyDocument($unsealed)['intact']);
    }

    // ── Ayudantes ────────────────────────────────────────────────────────────

    /** Nota creada y finalizada por las rutas reales del expediente (sella con las llaves de producción). */
    private function finalizedNoteVia(Patient $patient): ClinicalNote
    {
        $this->actingAs($this->doctor)->post("/patients/{$patient->id}/notes", [
            'type' => 'evolucion', 'content' => "Evolución del expediente #{$patient->id}: estable.",
        ])->assertSessionHasNoErrors();
        $note = ClinicalNote::where('patient_id', $patient->id)->latest('id')->firstOrFail();
        $this->post("/clinical-notes/{$note->id}/finalize")->assertSessionHasNoErrors();

        return $note->fresh();
    }

    /** Receta firmada por la ruta real (Expediente quirúrgico encendido solo para la prueba). */
    private function finalizedPrescriptionVia(Patient $patient): Prescription
    {
        Setting::set('expediente_qx_enabled', '1');
        $study = $this->study($patient);
        $this->actingAs($this->doctor)->put("/studies/{$study->id}/prescription", [
            'diagnosis' => 'Mastalgia',
            'indications' => 'Tomar con alimentos.',
            'items' => [['medication' => 'Paracetamol', 'dose' => '500 mg', 'frequency' => 'cada 8 h']],
            'finalize' => true,
        ])->assertSessionHasNoErrors();

        return Prescription::where('patient_id', $patient->id)->whereNotNull('finalized_at')->sole();
    }

    private function merge(Patient $source, Patient $target): PatientMerge
    {
        return app(PatientMergeService::class)->merge($source->fresh(), $target->fresh(), $this->admin, 'Duplicado para la prueba de sellos.');
    }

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

    private function patient(string $firstName): Patient
    {
        return Patient::create([
            'first_name' => $firstName, 'paternal_last_name' => 'Montoya', 'gender' => 'F',
            'birth_date' => '1992-01-30', 'state' => 'NO ESPECIFICADO', 'municipality' => 'NO ESPECIFICADO',
            'phone_primary' => '5550155871',
        ]);
    }

    private function study(Patient $patient): Study
    {
        $study = Study::create([
            'patient_id' => $patient->id, 'branch_id' => $this->branch->id, 'payer_id' => $this->payer->id,
            'study_date' => now(), 'status' => StudyStatus::EN_PROCESO,
        ]);
        $study->studyTypes()->attach($this->studyType->id);

        return $study;
    }
}

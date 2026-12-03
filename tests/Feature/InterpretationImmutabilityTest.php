<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\DocumentSeal;
use App\Models\Interpretation;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use App\Services\DocumentSealService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * INMUTABILIDAD de la interpretación aprobada (NOM-004) blindada con regresión.
 *
 * Complementa a InterpretationVersioningTest
 * (que prueba el versionado) verificando el resto de la verdad NOM-004:
 *
 *  - Al APROBAR, la interpretación queda sellada (cadena tamper-evident SHA-256): existe un
 *    DocumentSeal y verify() confirma que el contenido sellado coincide con el documento.
 *  - Reinterpretar tras aprobar NO edita la versión aprobada en sitio: la aprobada conserva
 *    su texto, su status 11 y su approved_at; la nueva versión nace en borrador (status 9).
 *    "Cambiar = nueva versión, nunca editar la previa".
 *  - Alterar el texto ya aprobado ROMPE el sello (verify() = false): la manipulación es
 *    detectable, que es justo lo que NOM-004 exige del expediente finalizado.
 *
 * @see App\Http\Controllers\InterpretationController::approve      (sellado en la aprobación)
 * @see App\Http\Controllers\InterpretationController::store        (reinterpretar = versionar)
 * @see App\Services\DocumentSealService                            (seal / verify)
 */
class InterpretationImmutabilityTest extends TestCase
{
    use RefreshDatabase;

    /** Las mismas claves que sella InterpretationController::approve. */
    private const SEAL_KEYS = ['study_id', 'study_type_id', 'user_id', 'text', 'version', 'approved_by'];

    /** Arma catálogos + paciente + estudio y devuelve [study, studyType]. */
    private function makeStudyAndType(): array
    {
        $modality = Modality::create(['name' => 'Radiografía', 'code' => 'CR']);
        $studyType = StudyType::create(['modality_id' => $modality->id, 'name' => 'Tórax PA']);
        $branch = Branch::create(['name' => 'Matriz']);
        $payer = Payer::create(['name' => 'Particular']);
        $patient = Patient::create([
            'first_name' => 'Juan',
            'paternal_last_name' => 'Pérez',
            'birth_date' => '1980-01-01',
            'municipality' => 'CHIHUAHUA',
            'phone_primary' => '6141234567',
        ]);
        $study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => $payer->id,
            'study_date' => now(),
        ]);

        // El servicio forma parte del estudio (store valida que la interpretación sea de uno de ellos).
        $study->studyTypes()->attach($studyType->id);

        return [$study, $studyType];
    }

    /** Médico radiólogo: dentro de los gates escribir-interpretacion Y aprobar-interpretacion. */
    private function makeMedico(): User
    {
        $branch = Branch::firstOrCreate(['name' => 'Matriz']);

        return User::create([
            'name' => 'Dr. Radiólogo',
            'email' => 'medico@test.local',
            'password' => bcrypt('secret'),
            'role' => UserRole::MEDICO->value,
            'branch_id' => $branch->id,
        ]);
    }

    /** Reconstruye el payload sellado a partir del estado ACTUAL del documento. */
    private function payloadOf(Interpretation $interp): array
    {
        return $interp->only(self::SEAL_KEYS);
    }

    public function test_al_aprobar_se_sella_la_interpretacion_y_el_sello_verifica(): void
    {
        [$study, $type] = $this->makeStudyAndType();
        $medico = $this->makeMedico();

        $this->actingAs($medico)->post(route('interpretations.store'), [
            'study_id' => $study->id,
            'study_type_id' => $type->id,
            'text' => 'Sin evidencia de consolidación.',
        ]);

        $interp = Interpretation::where('study_id', $study->id)->where('is_current', true)->firstOrFail();

        $this->actingAs($medico)->post(route('interpretations.approve', $interp->id), ['signature_ack' => 1]);

        $interp->refresh();
        $this->assertSame(11, (int) $interp->status, 'La interpretación debe quedar APROBADA (status 11).');
        $this->assertNotNull($interp->approved_at);

        // Existe un sello para ESTA interpretación y verifica contra su contenido aprobado.
        $this->assertDatabaseHas('document_seals', [
            'sealable_type' => Interpretation::class,
            'sealable_id' => $interp->id,
        ]);

        $seal = app(DocumentSealService::class);
        $this->assertTrue(
            $seal->verify($interp, $this->payloadOf($interp)),
            'El sello debe verificar el contenido recién aprobado.'
        );
    }

    public function test_reinterpretar_tras_aprobar_no_edita_en_sitio_conserva_la_version_aprobada(): void
    {
        [$study, $type] = $this->makeStudyAndType();
        $medico = $this->makeMedico();

        // v1: se escribe y se aprueba (queda firmada).
        $this->actingAs($medico)->post(route('interpretations.store'), [
            'study_id' => $study->id,
            'study_type_id' => $type->id,
            'text' => 'Texto aprobado original.',
        ]);
        $v1 = Interpretation::where('study_id', $study->id)->where('is_current', true)->firstOrFail();
        $this->actingAs($medico)->post(route('interpretations.approve', $v1->id), ['signature_ack' => 1]);

        // Reinterpretación: debe VERSIONAR, jamás editar la fila aprobada.
        $this->actingAs($medico)->post(route('interpretations.store'), [
            'study_id' => $study->id,
            'study_type_id' => $type->id,
            'text' => 'Corrección posterior.',
        ]);

        $v1->refresh();
        // La aprobada conserva TODO su estado: texto, status 11, approved_at; y sale de vigencia (NULL).
        $this->assertSame('Texto aprobado original.', $v1->text, 'La versión aprobada NO se edita en sitio.');
        $this->assertSame(11, (int) $v1->status);
        $this->assertNotNull($v1->approved_at);
        $rawV1 = DB::table('interpretations')->where('id', $v1->id)->first();
        $this->assertNull($rawV1->is_current, 'La aprobada previa queda is_current = NULL (no false).');

        // La nueva versión nace en borrador (status 9), vigente y con el texto nuevo.
        $vigente = Interpretation::where('study_id', $study->id)->where('is_current', true)->firstOrFail();
        $this->assertNotSame($v1->id, $vigente->id);
        $this->assertSame(2, (int) $vigente->version);
        $this->assertSame(9, (int) $vigente->status, 'La nueva versión NO hereda la aprobación.');
        $this->assertSame('Corrección posterior.', $vigente->text);

        // El sello de la aprobada sigue siendo válido: el histórico permanece íntegro.
        $seal = app(DocumentSealService::class);
        $this->assertTrue(
            $seal->verify($v1, $this->payloadOf($v1)),
            'El sello de la versión aprobada debe seguir verificando tras la reinterpretación.'
        );
    }

    public function test_alterar_el_texto_aprobado_rompe_el_sello(): void
    {
        [$study, $type] = $this->makeStudyAndType();
        $medico = $this->makeMedico();

        $this->actingAs($medico)->post(route('interpretations.store'), [
            'study_id' => $study->id,
            'study_type_id' => $type->id,
            'text' => 'Diagnóstico firmado.',
        ]);
        $interp = Interpretation::where('study_id', $study->id)->where('is_current', true)->firstOrFail();
        $this->actingAs($medico)->post(route('interpretations.approve', $interp->id), ['signature_ack' => 1]);

        $seal = app(DocumentSealService::class);
        $interp->refresh();
        $this->assertTrue($seal->verify($interp, $this->payloadOf($interp)), 'Precondición: el sello verifica.');

        // Manipulación directa en BD (sin pasar por el versionado): el sello debe delatarla.
        DB::table('interpretations')->where('id', $interp->id)->update(['text' => 'Texto adulterado.']);
        $adulterada = Interpretation::findOrFail($interp->id);

        $this->assertFalse(
            $seal->verify($adulterada, $this->payloadOf($adulterada)),
            'Alterar el contenido aprobado debe romper la verificación del sello (tamper-evident).'
        );

        // El sello sigue siendo el original (append-only): no se reescribió al adulterar el texto.
        $this->assertSame(1, DocumentSeal::where('sealable_id', $interp->id)->count());
    }
}

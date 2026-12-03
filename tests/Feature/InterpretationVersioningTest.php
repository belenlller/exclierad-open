<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Interpretation;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Verdad del dominio de las INTERPRETACIONES blindada con tests de regresión.
 *
 * Segundo corte de M-002 (metas de auditoría del proyecto), complementa a PaymentBillingTest:
 *  - Una sola interpretación VIGENTE por (study_id, study_type_id): al reinterpretar se
 *    versiona (version + 1) y solo queda un is_current = true.
 *  - Las versiones viejas se marcan is_current = NULL (nunca false): MariaDB/SQLite permiten
 *    múltiples NULL en el índice unique → el historial funciona sin romper la unicidad.
 *  - El índice unique (study_id, study_type_id, is_current) impide DOS vigentes a nivel BD.
 *  - Autorización por rol: sin el gate `escribir-interpretacion` (solo médicos) el guardado
 *    se rechaza (403).
 *
 * @see InterpretationController::store  (versionado)
 * @see database/migrations/2026_06_03_000013_create_interpretations_table.php  (unique index)
 */
class InterpretationVersioningTest extends TestCase
{
    use RefreshDatabase;

    /** Arma catálogos + paciente + estudio y devuelve [study, studyType]. */
    private function makeStudyAndType(): array
    {
        $modality = Modality::create(['name' => 'Radiografía', 'code' => 'CR']);
        $studyType = StudyType::create([
            'modality_id' => $modality->id,
            'name' => 'Tórax PA',
        ]);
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

    /** Médico radiólogo (único rol dentro del gate `escribir-interpretacion`). */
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

    public function test_solo_una_vigente_por_estudio_y_tipo_tras_reinterpretar(): void
    {
        [$study, $type] = $this->makeStudyAndType();
        $medico = $this->makeMedico();

        // Primera interpretación (versión 1).
        $this->actingAs($medico)->post(route('interpretations.store'), [
            'study_id' => $study->id,
            'study_type_id' => $type->id,
            'text' => 'Hallazgos iniciales.',
        ]);

        // Reinterpretación (debe versionar, no editar la previa).
        $this->actingAs($medico)->post(route('interpretations.store'), [
            'study_id' => $study->id,
            'study_type_id' => $type->id,
            'text' => 'Hallazgos corregidos.',
        ]);

        // Historial: 2 filas, exactamente 1 vigente, la vigente es la versión 2.
        $this->assertDatabaseCount('interpretations', 2);

        $vigentes = Interpretation::where('study_id', $study->id)
            ->where('study_type_id', $type->id)
            ->where('is_current', true)
            ->get();

        $this->assertCount(1, $vigentes, 'Debe existir una sola interpretación vigente.');
        $this->assertSame(2, (int) $vigentes->first()->version);
        $this->assertSame('Hallazgos corregidos.', $vigentes->first()->text);
    }

    public function test_version_previa_se_marca_is_current_null_nunca_false(): void
    {
        [$study, $type] = $this->makeStudyAndType();
        $medico = $this->makeMedico();

        $this->actingAs($medico)->post(route('interpretations.store'), [
            'study_id' => $study->id,
            'study_type_id' => $type->id,
            'text' => 'Versión 1.',
        ]);
        $this->actingAs($medico)->post(route('interpretations.store'), [
            'study_id' => $study->id,
            'study_type_id' => $type->id,
            'text' => 'Versión 2.',
        ]);

        // La verdad crítica: la versión vieja queda con is_current = NULL,
        // NUNCA false/0 (false rompería la unicidad al colisionar con otra vieja). Se lee el
        // valor CRUDO de la BD para no confundir null con el cast boolean del modelo.
        $vieja = DB::table('interpretations')
            ->where('study_id', $study->id)
            ->where('version', 1)
            ->first();

        $this->assertNotNull($vieja);
        $this->assertNull($vieja->is_current, 'La versión previa debe quedar en NULL, no en false/0.');

        // Ninguna fila del historial puede tener is_current = 0 (false).
        $this->assertSame(
            0,
            DB::table('interpretations')->where('is_current', 0)->count(),
            'Ninguna versión debe marcarse con false; solo NULL o true.'
        );
    }

    public function test_indice_unico_bloquea_dos_vigentes_a_nivel_bd(): void
    {
        [$study, $type] = $this->makeStudyAndType();
        $medico = $this->makeMedico();

        Interpretation::create([
            'study_id' => $study->id,
            'study_type_id' => $type->id,
            'user_id' => $medico->id,
            'text' => 'Vigente A',
            'is_current' => true,
            'version' => 1,
            'status' => 9,
        ]);

        // Segundo vigente para el mismo (study, type): el índice unique lo rechaza en BD.
        $this->expectException(QueryException::class);

        Interpretation::create([
            'study_id' => $study->id,
            'study_type_id' => $type->id,
            'user_id' => $medico->id,
            'text' => 'Vigente B (ilegal)',
            'is_current' => true,
            'version' => 2,
            'status' => 9,
        ]);
    }

    public function test_solo_medico_puede_escribir_interpretacion(): void
    {
        [$study, $type] = $this->makeStudyAndType();
        $branch = Branch::firstOrCreate(['name' => 'Matriz']);

        // RECEPCIÓN cobra, pero NO está en el gate `escribir-interpretacion` (solo médicos).
        $recepcion = User::create([
            'name' => 'Recepción',
            'email' => 'recepcion@test.local',
            'password' => bcrypt('secret'),
            'role' => UserRole::RECEPCION->value,
            'branch_id' => $branch->id,
        ]);

        $response = $this->actingAs($recepcion)->post(route('interpretations.store'), [
            'study_id' => $study->id,
            'study_type_id' => $type->id,
            'text' => 'Intento no autorizado.',
        ]);

        $response->assertForbidden(); // 403 por middleware can:escribir-interpretacion
        $this->assertDatabaseCount('interpretations', 0);
    }
}

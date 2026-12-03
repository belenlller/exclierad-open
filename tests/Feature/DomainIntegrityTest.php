<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Verdades de INTEGRIDAD del esquema blindadas con tests de regresión.
 *
 * Complementa a PaymentBillingTest e InterpretationVersioningTest cubriendo invariantes que hasta ahora no
 * tenían red de regresión:
 *
 *  - FKs a catálogos con restrictOnDelete, NUNCA cascade: no se puede borrar un
 *    catálogo (branch, payer, modality) del que cuelgan datos; el borrado se rechaza en la BD.
 *  - Datos clínicos del paciente: cascade solo donde tiene sentido clínico (studies.patient_id).
 *  - audit_log append-only y que SOBREVIVE al borrado de PHI (NOM-004/LFPDPPP):
 *    sin columna updated_at + patient_id/study_id en nullOnDelete → la bitácora nunca se borra.
 *
 * @see database/migrations/2026_06_03_000010_create_studies_table.php        (branch/payer restrict, patient cascade)
 * @see database/migrations/0001_01_01_000000_create_users_table.php:41       (study_types.modality_id restrict)
 * @see database/migrations/2026_06_14_000010_fix_audit_log_description_and_phi_cascade.php (nullOnDelete)
 * @see database/migrations/2026_06_03_000023_create_audit_log_table.php      (solo created_at, sin updated_at)
 */
class DomainIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private function makeCatalogs(): array
    {
        $modality = Modality::create(['name' => 'Radiografía', 'code' => 'CR']);
        $studyType = StudyType::create(['modality_id' => $modality->id, 'name' => 'Tórax PA']);
        $branch = Branch::create(['name' => 'Matriz']);
        $payer = Payer::create(['name' => 'Particular']);

        return compact('modality', 'studyType', 'branch', 'payer');
    }

    private function makePatient(): Patient
    {
        return Patient::create([
            'first_name' => 'Juan',
            'paternal_last_name' => 'Pérez',
            'birth_date' => '1980-01-01',
            'municipality' => 'CHIHUAHUA',
            'phone_primary' => '6141234567',
        ]);
    }

    private function makeStudy(array $cat, Patient $patient): Study
    {
        return Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $cat['branch']->id,
            'payer_id' => $cat['payer']->id,
            'study_date' => now(),
        ]);
    }

    public function test_no_se_puede_borrar_una_sucursal_con_estudios(): void
    {
        $cat = $this->makeCatalogs();
        $this->makeStudy($cat, $this->makePatient());

        // restrictOnDelete: la BD rechaza el borrado del catálogo con dependientes.
        $this->expectException(QueryException::class);
        $cat['branch']->delete();
    }

    public function test_no_se_puede_borrar_un_pagador_con_estudios(): void
    {
        $cat = $this->makeCatalogs();
        $this->makeStudy($cat, $this->makePatient());

        $this->expectException(QueryException::class);
        $cat['payer']->delete();
    }

    public function test_no_se_puede_borrar_una_modalidad_con_tipos_de_estudio(): void
    {
        // Catálogo-a-catálogo: study_types.modality_id es restrict.
        $cat = $this->makeCatalogs();

        $this->expectException(QueryException::class);
        $cat['modality']->delete();
    }

    public function test_borrar_paciente_arrastra_sus_estudios_cascade_clinico(): void
    {
        // Cascade SÍ tiene sentido clínico aquí: el estudio pertenece al paciente.
        $cat = $this->makeCatalogs();
        $patient = $this->makePatient();
        $study = $this->makeStudy($cat, $patient);

        $patient->delete();

        $this->assertDatabaseMissing('studies', ['id' => $study->id]);
        // Los catálogos NO se tocan: siguen existiendo.
        $this->assertDatabaseHas('branches', ['id' => $cat['branch']->id]);
        $this->assertDatabaseHas('payers', ['id' => $cat['payer']->id]);
    }

    public function test_audit_log_sobrevive_al_borrado_del_paciente(): void
    {
        // NOM-004 / LFPDPPP: la bitácora debe SOBREVIVIR al borrado de PHI (nullOnDelete).
        $cat = $this->makeCatalogs();
        $patient = $this->makePatient();
        $study = $this->makeStudy($cat, $patient);

        $log = AuditLog::create([
            'action' => 'VIEW_STUDY',
            'description' => 'Acceso a estudio antes de borrar al paciente',
            'patient_id' => $patient->id,
            'study_id' => $study->id,
        ]);

        $patient->delete(); // arrastra el estudio (cascade), pero NO la bitácora.

        $survivor = AuditLog::find($log->id);
        $this->assertNotNull($survivor, 'La bitácora no debe borrarse con el paciente.');
        $this->assertNull($survivor->patient_id, 'patient_id debe quedar NULL, no arrastrar el borrado.');
        $this->assertNull($survivor->study_id, 'study_id debe quedar NULL, no arrastrar el borrado.');
        $this->assertSame('VIEW_STUDY', $survivor->action);
    }

    public function test_audit_log_es_append_only_sin_columna_updated_at(): void
    {
        // Append-only estructural: sin columna updated_at + const UPDATED_AT en null.
        $this->assertFalse(
            Schema::hasColumn('audit_log', 'updated_at'),
            'audit_log no debe tener columna updated_at (append-only).'
        );
        $this->assertNull(AuditLog::UPDATED_AT, 'El modelo AuditLog debe declarar UPDATED_AT = null.');

        // Al crear una fila, Eloquent no intenta escribir updated_at (rompería sin la columna).
        $log = AuditLog::create(['action' => 'CREATE_AUDIT']);
        $this->assertNotNull($log->created_at, 'created_at sí se sella al insertar.');
        $this->assertFalse(array_key_exists('updated_at', $log->getAttributes()));
    }
}

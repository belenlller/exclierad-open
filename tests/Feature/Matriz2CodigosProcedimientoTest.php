<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\ProcedureCode;
use App\Models\StudyProcedureCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Matriz 2, renglón 59: códigos de procedimientos CIE-9-MC y CIE-10 cargados por archivo, por tipo de estudio y
 * registrados en cada estudio, con permisos y bitácora.
 */
class Matriz2CodigosProcedimientoTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    public function test_carga_por_archivo_codigos_por_tipo_y_registro_en_el_estudio(): void
    {
        $admin = $this->staff(UserRole::ADMIN, null);
        // Datos ficticios con el formato del catálogo (código, descripción).
        $csv = "codigo,descripcion\n88.01,TOMOGRAFIA COMPUTARIZADA DE ABDOMEN DE PRUEBA\n88.97,RESONANCIA MAGNETICA DE PRUEBA\nmal código,x\n";
        $file = UploadedFile::fake()->createWithContent('cie9.csv', $csv);
        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main))->post('/catalogos/procedimientos-cie/importar', ['system' => 'CIE9MC', 'file' => $file])->assertForbidden();
        $this->actingAs($admin)->post('/catalogos/procedimientos-cie/importar', ['system' => 'CIE9MC', 'file' => $file])->assertSessionHasNoErrors();
        $this->assertSame(2, ProcedureCode::where('system', 'CIE9MC')->count());
        $this->assertTrue(AuditLog::where('action', 'PROCEDURE_CODES_IMPORTED')->exists());

        $this->actingAs($admin)->put("/catalogos/procedimientos-cie/tipos/{$this->studyType->id}", ['codes' => ['CIE9MC:88.97']])->assertSessionHasNoErrors();
        $study = $this->studyIn($this->main);
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);
        $data = $this->actingAs($tecnico)->getJson("/estudios/{$study->id}/procedimientos-cie")->assertOk()->json();
        $this->assertSame('88.97', $data['suggested'][0]['code']);
        $this->assertSame('RESONANCIA MAGNETICA DE PRUEBA', $data['suggested'][0]['description']);

        $this->actingAs($tecnico)->postJson("/estudios/{$study->id}/procedimientos-cie", ['system' => 'CIE9MC', 'code' => '88.97'])->assertOk()->assertJsonPath('codes.0.code', '88.97');
        $this->actingAs($tecnico)->postJson("/estudios/{$study->id}/procedimientos-cie", ['system' => 'CIE9MC', 'code' => '99.99'])->assertStatus(422);
        $this->assertTrue(AuditLog::where('action', 'STUDY_PROCEDURE_CODE_ADDED')->where('study_id', $study->id)->exists());
        $this->actingAs($this->staff(UserRole::TECNICO, $this->other))->getJson("/estudios/{$study->id}/procedimientos-cie")->assertForbidden();
        $this->actingAs($this->staff(UserRole::DOCTOR, null))->postJson("/estudios/{$study->id}/procedimientos-cie", ['system' => 'CIE9MC', 'code' => '88.01'])->assertForbidden();

        $code = StudyProcedureCode::first();
        $this->actingAs($tecnico)->deleteJson("/estudios/{$study->id}/procedimientos-cie/{$code->id}")->assertOk()->assertJsonCount(0, 'codes');
        $this->actingAs($tecnico)->getJson('/catalogos/procedimientos-cie/buscar?q=resonancia')->assertOk()->assertJsonPath('0.code', '88.97');
    }
}

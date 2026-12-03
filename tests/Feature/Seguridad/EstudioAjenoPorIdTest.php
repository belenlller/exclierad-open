<?php

namespace Tests\Feature\Seguridad;

use App\Enums\UserRole;
use App\Models\Material;
use App\Models\Setting;
use App\Models\StudyAiAnalysis;
use App\Models\StudyDiagnosis;
use App\Models\StudyImage;
use App\Models\StudyMaterialConsumption;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-23. Las escrituras de la pestaña de Procedimientos tomaban cualquier id de
 * estudio: un técnico de una unidad ligaba al PACS, adjuntaba DICOM o un enlace externo, agregaba
 * diagnósticos, reescribía los insumos (y el inventario) y leía los hallazgos de la IA de un estudio de otra
 * unidad. Ahora rige StudyAccess::canAttend, la misma regla con la que la bandeja le enseña sus estudios.
 * Datos ficticios.
 */
class EstudioAjenoPorIdTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::flushCache();
    }

    public function test_ligar_el_estudio_de_otra_unidad_a_un_uid_del_pacs_da_403(): void
    {
        $ajeno = $this->studyIn($this->other);
        $ajeno->forceFill(['pacs_study_uid' => '2.25.111'])->save();
        $propio = $this->studyIn($this->main);
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);

        $this->actingAs($tecnico)->postJson("/studies/{$ajeno->id}/dicom/pacs-uid", ['pacs_study_uid' => '2.25.999'])->assertForbidden();
        $this->assertSame('2.25.111', $ajeno->fresh()->pacs_study_uid);

        $this->actingAs($tecnico)->postJson("/studies/{$ajeno->id}/dicom/pacs", ['pacs_url' => 'https://visor.ejemplo.test/x'])->assertForbidden();
        $this->actingAs($tecnico)->postJson("/studies/{$ajeno->id}/dicom/init", ['file_name' => 'a.zip', 'size_bytes' => 10, 'total_chunks' => 1])->assertForbidden();
        $this->actingAs($tecnico)->postJson("/studies/{$ajeno->id}/dicom/pacs-prepare")->assertForbidden();
        $this->assertSame(0, StudyImage::where('study_id', $ajeno->id)->count());

        // En su unidad, todo sigue igual.
        $this->actingAs($tecnico)->postJson("/studies/{$propio->id}/dicom/pacs-uid", ['pacs_study_uid' => '2.25.222'])->assertOk();
        $this->assertSame('2.25.222', $propio->fresh()->pacs_study_uid);
        $this->actingAs($tecnico)->postJson("/studies/{$propio->id}/dicom/pacs", ['pacs_url' => 'https://visor.ejemplo.test/y'])->assertOk();
    }

    public function test_diagnosticos_e_insumos_de_un_estudio_de_otra_unidad_dan_403(): void
    {
        $ajeno = $this->studyIn($this->other);
        $propio = $this->studyIn($this->main);
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);
        $material = Material::create(['name' => 'Medio de contraste de prueba']);
        StudyMaterialConsumption::create(['study_id' => $ajeno->id, 'material_id' => $material->id, 'quantity' => 2]);

        $this->actingAs($tecnico)->post("/studies/{$ajeno->id}/diagnoses", ['cie_title' => 'Diagnóstico ficticio', 'kind' => array_key_first(StudyDiagnosis::KINDS)])
            ->assertForbidden();
        $this->assertSame(0, StudyDiagnosis::where('study_id', $ajeno->id)->count());

        // Vaciar la lista borraba el consumo ajeno y devolvía existencias a su inventario.
        $this->actingAs($tecnico)->put("/studies/{$ajeno->id}/materials", ['items' => []])->assertForbidden();
        $this->assertSame(1, StudyMaterialConsumption::where('study_id', $ajeno->id)->count());

        $ajenoDx = StudyDiagnosis::create(['study_id' => $ajeno->id, 'cie_title' => 'Otro ficticio', 'kind' => array_key_first(StudyDiagnosis::KINDS)]);
        $administrativo = $this->staff(UserRole::ADMINISTRATIVO, $this->main);
        $this->actingAs($administrativo)->delete("/diagnoses/{$ajenoDx->id}")->assertForbidden();
        $this->assertNotNull($ajenoDx->fresh());

        $this->actingAs($tecnico)->post("/studies/{$propio->id}/diagnoses", ['cie_title' => 'Diagnóstico ficticio', 'kind' => array_key_first(StudyDiagnosis::KINDS)])
            ->assertRedirect();
        $this->assertSame(1, StudyDiagnosis::where('study_id', $propio->id)->count());
    }

    public function test_los_hallazgos_de_la_ia_de_un_estudio_de_otra_unidad_no_se_leen(): void
    {
        $ajeno = $this->studyIn($this->other);
        StudyAiAnalysis::create(['study_id' => $ajeno->id, 'status' => 'ready', 'result_text' => 'Hallazgo ficticio de la IA', 'feature' => 'apoyo']);
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);

        $res = $this->actingAs($tecnico)->getJson("/interpretations/{$ajeno->id}/ai-analyses");

        $res->assertNotFound();
        $this->assertStringNotContainsString('Hallazgo ficticio', (string) $res->getContent());
    }
}

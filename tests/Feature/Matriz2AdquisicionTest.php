<?php

namespace Tests\Feature;

use App\Domain\Matriz2\AcquisitionImporter;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Material;
use App\Models\StudyAcquisition;
use App\Models\StudyMaterialConsumption;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Matriz 2, renglones 47 y 48: documentación de la adquisición (a mano, cabeceras DICOM y MPPS), mediciones de la
 * modalidad desde un SR y materiales consumidos con nombre, cantidad y unidad.
 */
class Matriz2AdquisicionTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    public function test_lee_las_cabeceras_dicom_de_rx_rm_us_y_el_sr(): void
    {
        $parsed = AcquisitionImporter::fromTags([
            ['modality' => 'CR', 'tags' => ['KVP' => '81', 'XRayTubeCurrent' => '250', 'Exposure' => '12', 'FilterType' => 'AL 1.0',
                'FocalSpots' => '0.6', 'ImageAndFluoroscopyAreaDoseProduct' => '1.84', 'EntranceDoseInmGy' => '0.42', 'BodyPartExamined' => 'CHEST']],
            ['modality' => 'MR', 'tags' => ['ReceiveCoilName' => 'HEAD 16', 'SequenceName' => '*tse2d1_15', 'RepetitionTime' => '4000', 'EchoTime' => '95']],
            ['modality' => 'MR', 'tags' => ['SequenceName' => '*fl3d1', 'RepetitionTime' => '500', 'EchoTime' => '10']],
            ['modality' => 'US', 'tags' => ['TransducerData' => 'C5-1']],
            ['modality' => 'SR', 'tags' => ['ContentSequence' => [
                ['ValueType' => 'CONTAINER', 'ContentSequence' => [
                    ['ValueType' => 'NUM', 'ConceptNameCodeSequence' => [['CodeMeaning' => 'Biparietal Diameter']],
                        'MeasuredValueSequence' => [['NumericValue' => '48.2', 'MeasurementUnitsCodeSequence' => [['CodeValue' => 'mm']]]]],
                    ['ValueType' => 'NUM', 'ConceptNameCodeSequence' => [['CodeMeaning' => 'DLP Total']],
                        'MeasuredValueSequence' => [['NumericValue' => '612', 'MeasurementUnitsCodeSequence' => [['CodeValue' => 'mGy.cm']]]]],
                ]],
            ]]],
        ]);
        $f = $parsed['fields'];
        $this->assertSame('81', $f['kvp']);
        $this->assertSame('1.84', $f['dap']);
        $this->assertSame('AL 1.0', $f['filter']);
        $this->assertSame('0.6', $f['focal_spot']);
        $this->assertSame('CHEST', $f['body_part']);
        $this->assertSame('HEAD 16', $f['mr_coils']);
        $this->assertSame('*tse2d1_15, *fl3d1', $f['mr_sequences']);
        $this->assertStringStartsWith('T2', $f['mr_weighting']);
        $this->assertSame('C5-1', $f['transducer']);
        $this->assertSame('612', $f['dlp_mgycm']);
        $this->assertCount(2, $parsed['measurements']);
        $this->assertSame(['name' => 'Biparietal Diameter', 'value' => '48.2', 'unit' => 'mm'], $parsed['measurements'][0]);
    }

    public function test_el_mpps_completado_trae_dosis_e_insumos_sin_pisar_lo_capturado(): void
    {
        $study = $this->studyIn($this->main);
        StudyAcquisition::create(['study_id' => $study->id, 'kvp' => '70', 'source' => 'manual']);
        app(AcquisitionImporter::class)->fromMpps($study, [
            '00400300' => '35 ', '00400302' => '0.5 ', '0018115E' => '2.6 ',
            '0040030E' => [['00180060' => '90', '00188151' => '5000', '00181160' => 'CU 0.1']],
            '00400320' => [[
                '00400296' => [['00080104' => 'Medio de contraste yodado']],
                '00400293' => [['00400294' => '80', '00400295' => [['00080104' => 'ml']]]],
            ]],
        ]);
        $acq = StudyAcquisition::where('study_id', $study->id)->first();
        $this->assertSame('70', $acq->kvp, 'lo capturado a mano no se pisa');
        $this->assertSame('35', $acq->fluoro_time_s);
        $this->assertSame('50', $acq->entrance_dose_mgy); // 0.5 dGy = 50 mGy
        $this->assertSame('2.6', $acq->dap);
        $this->assertSame('5', $acq->tube_current_ma);
        $this->assertSame('CU 0.1', $acq->filter);
        $this->assertSame([['name' => 'Medio de contraste yodado', 'quantity' => '80', 'unit' => 'ml']], $acq->supplies);
        $this->assertSame('manual+mpps', $acq->source);
    }

    public function test_captura_a_mano_y_materiales_por_http_con_permisos(): void
    {
        $study = $this->studyIn($this->main);
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);
        $this->actingAs($tecnico)->putJson("/estudios/{$study->id}/adquisicion", [
            'kvp' => '120', 'ctdivol_mgy' => '12.4', 'sedation' => 'Midazolam 2 mg IV', 'mr_coils' => null,
        ])->assertOk()->assertJsonFragment(['key' => 'sedation', 'label' => 'Sedación', 'value' => 'Midazolam 2 mg IV']);
        $this->assertTrue(AuditLog::where('action', 'STUDY_ACQUISITION_UPDATED')->where('study_id', $study->id)->exists());

        $material = Material::create(['name' => 'Jeringa de 20 ml', 'measure_unit' => 'pieza']);
        StudyMaterialConsumption::create(['study_id' => $study->id, 'material_id' => $material->id, 'quantity' => 2, 'recorded_by' => $tecnico->id]);
        $this->actingAs($tecnico)->getJson("/estudios/{$study->id}/adquisicion")->assertOk()
            ->assertJsonPath('materials.0', ['name' => 'Jeringa de 20 ml', 'quantity' => 2, 'unit' => 'pieza']);

        // Otra sede no lo ve; el médico lo ve pero no captura.
        $this->actingAs($this->staff(UserRole::TECNICO, $this->other))->getJson("/estudios/{$study->id}/adquisicion")->assertForbidden();
        $medico = $this->staff(UserRole::MEDICO, null);
        $this->actingAs($medico)->getJson("/estudios/{$study->id}/adquisicion")->assertOk();
        $this->actingAs($medico)->putJson("/estudios/{$study->id}/adquisicion", ['kvp' => '1'])->assertForbidden();
        // Sin PACS configurado, importar lo dice sin romper nada.
        $this->actingAs($tecnico)->postJson("/estudios/{$study->id}/adquisicion/importar")->assertOk()->assertJsonPath('result.imported', false);
    }

    public function test_region_corporal_propuesta_y_guardada_en_el_mapa_anatomico(): void
    {
        $this->studyType->update(['name' => 'RM de rodilla derecha de prueba']);
        $study = $this->studyIn($this->main);
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);

        $body = $this->actingAs($tecnico)->getJson("/estudios/{$study->id}/adquisicion")->assertOk()->json('body');
        $this->assertTrue($body['suggested']);
        $this->assertSame('cuerpo', $body['map']);
        $this->assertSame('Rodilla', $body['marks'][0]['text']);
        $this->assertSame('mama', \App\Domain\Matriz2\BodyRegion::guess('Mastografía bilateral')['map']);
        $this->assertNull(\App\Domain\Matriz2\BodyRegion::guess('Consulta'));

        $this->actingAs($tecnico)->putJson("/estudios/{$study->id}/adquisicion", [
            'body_map' => 'cuerpo', 'body_marks' => [['x' => 0.37, 'y' => 0.76, 'text' => 'Rodilla derecha, cara medial']],
        ])->assertOk()->assertJsonPath('body.suggested', false)->assertJsonPath('body.marks.0.text', 'Rodilla derecha, cara medial');
        $this->actingAs($tecnico)->putJson("/estudios/{$study->id}/adquisicion", ['body_marks' => [['x' => 2, 'y' => 0.5]]])->assertStatus(422);
    }
}

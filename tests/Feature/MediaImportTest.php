<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\MediaImport;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\Feature\Concerns\MakesDicomMedia;
use Tests\TestCase;

/**
 * Carga de estudios previos desde CD/DVD (cédula 6): un disco de otro centro hecho con dcmmkdir, subido por
 * partes, validado con dcmdump, conciliado con el expediente (dcmodify) y enviado por C-STORE (dcmsend) a un
 * storescp real en un puerto alto. Todo ficticio.
 */
class MediaImportTest extends TestCase
{
    use BuildsPortalFixtures;
    use MakesDicomMedia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Setting::flushCache();
        $this->setUpDicomMedia();
        $this->setUpPortalFixtures();
        Storage::fake('local');
    }

    /** Disco de «otro centro»: 2 estudios (uno con 2 cortes), DICOMDIR y un archivo que no es DICOM. */
    private function externalDisc(): array
    {
        $disc = $this->dicomTmp.'/cd';
        File::ensureDirectoryExists($disc.'/DICOM/A');
        $o = ['patient_id' => 'EXT-998877', 'name' => 'PRUEBA IMPORTA^ROSA'];
        $this->makeCtSlice($disc.'/DICOM/A/IM1', $o + ['study' => '2.25.71', 'series' => '2.25.71.1', 'instance' => 1, 'date' => '20250105']);
        $this->makeCtSlice($disc.'/DICOM/A/IM2', $o + ['study' => '2.25.71', 'series' => '2.25.71.1', 'instance' => 2, 'date' => '20250105']);
        $this->makeCtSlice($disc.'/DICOM/A/IM3', $o + ['study' => '2.25.72', 'series' => '2.25.72.1', 'date' => '20240820', 'modality' => 'MR']);
        $this->dcmtk(['dcmmkdir', '+I', '+r', '+id', $disc, '+D', $disc.'/DICOMDIR', 'DICOM']);
        file_put_contents($disc.'/AUTORUN.INF', "[autorun]\r\n");

        return [$disc, ['DICOMDIR' => $disc.'/DICOMDIR', 'AUTORUN.INF' => $disc.'/AUTORUN.INF',
            'DICOM/A/IM1' => $disc.'/DICOM/A/IM1', 'DICOM/A/IM2' => $disc.'/DICOM/A/IM2', 'DICOM/A/IM3' => $disc.'/DICOM/A/IM3']];
    }

    /** Sube un archivo en partes de 8 KB, como el navegador (en orden, append-only). */
    private function upload(int $importId, int $index, string $relative, string $path): void
    {
        $bytes = file_get_contents($path);
        foreach (str_split($bytes, 8192) ?: [''] as $n => $part) {
            $this->post("/medios/importar/{$importId}/parte", [
                'index' => $index, 'offset' => $n * 8192, 'path' => $relative,
                'chunk' => UploadedFile::fake()->createWithContent('parte', $part),
            ], ['Accept' => 'application/json'])->assertOk();
        }
    }

    public function test_carpeta_del_cd_se_valida_concilia_y_llega_al_pacs(): void
    {
        [, $files] = $this->externalDisc();
        [, $received] = $this->startStoreScp();
        $patient = $this->patient(['first_name' => 'Rosa', 'paternal_last_name' => 'Prueba', 'maternal_last_name' => 'Importa', 'birth_date' => '1985-04-12']);
        $this->actingAs($this->staff(UserRole::RECEPCION));

        $id = $this->postJson('/medios/importar', ['label' => 'CD externo'])->assertCreated()->json('import.id');
        $i = 0;
        foreach ($files as $rel => $path) {
            $this->upload($id, $i++, 'CD/'.$rel, $path);
        }
        $res = $this->postJson("/medios/importar/{$id}/analizar")->assertOk()
            ->assertJsonPath('import.status', MediaImport::ANALYZED)
            ->assertJsonPath('import.has_dicomdir', true)
            ->assertJsonPath('import.invalid', 1) // AUTORUN.INF
            ->assertJsonCount(2, 'import.studies')
            ->assertJsonPath('suggestions.0.id', $patient->id); // mismo nombre y fecha de nacimiento
        $this->assertSame('2.25.71', $res->json('import.studies.0.uid')); // el más reciente primero
        $this->assertSame(2, $res->json('import.studies.0.instances'));

        // Solo el estudio de 2025.
        $this->postJson("/medios/importar/{$id}/enviar", ['patient_id' => $patient->id, 'uids' => ['2.25.71']])
            ->assertOk()->assertJsonPath('import.sent', 2)->assertJsonPath('import.failed', 0);

        $got = $this->received($received);
        $this->assertCount(2, $got);
        foreach ($got as $f) {
            $this->assertSame((string) $patient->id, $this->dicomTag($f, '0010,0020'));
            $this->assertSame('Prueba Importa^Rosa', $this->dicomTag($f, '0010,0010'));
            $this->assertSame('2.25.71', $this->dicomTag($f, '0020,000D'));
            // IRWF: el ID del disco queda como «otro ID» con su emisor.
            $this->assertSame('EXT-998877', $this->dicomTag($f, '0010,1002[0].0010,0020'));
            $this->assertSame('MEDIO EXTERNO', $this->dicomTag($f, '0010,1002[0].0010,0021'));
        }
        // Sin copias locales después de enviar; el resumen se queda.
        Storage::disk('local')->assertMissing('medios/importaciones/'.MediaImport::find($id)->uuid);
        $this->assertSame(MediaImport::SENT, MediaImport::find($id)->status);
        $this->assertTrue(AuditLog::where('action', 'PACS_MEDIA_IMPORT')->where('patient_id', $patient->id)->exists());
    }

    public function test_zip_tambien_se_acepta(): void
    {
        [, $files] = $this->externalDisc();
        $zip = $this->zipOf($files);
        $this->actingAs($this->staff(UserRole::TECNICO));
        $id = $this->postJson('/medios/importar')->assertCreated()->json('import.id');
        $this->upload($id, 0, 'cd.zip', $zip);
        $this->postJson("/medios/importar/{$id}/analizar")->assertOk()
            ->assertJsonPath('import.has_dicomdir', true)->assertJsonCount(2, 'import.studies');
    }

    public function test_partes_fuera_de_orden_ajenas_o_sin_permiso_se_rechazan(): void
    {
        $this->actingAs($recepcion = $this->staff(UserRole::RECEPCION));
        $id = $this->postJson('/medios/importar')->assertCreated()->json('import.id');
        $this->post("/medios/importar/{$id}/parte", ['index' => 0, 'offset' => 100,
            'chunk' => UploadedFile::fake()->createWithContent('parte', 'x')], ['Accept' => 'application/json'])->assertStatus(422);

        $this->actingAs($this->staff(UserRole::RECEPCION));
        $this->postJson("/medios/importar/{$id}/analizar")->assertNotFound(); // de otro usuario

        foreach ([UserRole::MEDICO, UserRole::DOCTOR, UserRole::CAPTURISTA, UserRole::DEPENDENCIA] as $role) {
            $this->actingAs($this->staff($role))->postJson('/medios/importar')->assertForbidden();
        }
    }

    public function test_un_medio_sin_dicom_no_se_puede_enviar(): void
    {
        $this->actingAs($this->staff(UserRole::RECEPCION));
        $id = $this->postJson('/medios/importar')->json('import.id');
        $txt = $this->dicomTmp.'/nota.txt';
        file_put_contents($txt, 'sin imagenes');
        $this->upload($id, 0, 'nota.txt', $txt);
        $this->postJson("/medios/importar/{$id}/analizar")->assertOk()->assertJsonPath('import.status', MediaImport::FAILED);
        $patient = $this->patient();
        $this->postJson("/medios/importar/{$id}/enviar", ['patient_id' => $patient->id, 'uids' => ['2.25.1']])->assertStatus(422);
    }
}

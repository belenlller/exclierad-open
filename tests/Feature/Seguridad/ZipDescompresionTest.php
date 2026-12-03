<?php

namespace Tests\Feature\Seguridad;

use App\Domain\Clinical\Services\DicomImageService;
use App\Domain\Clinical\Services\LocalDicomService;
use App\Enums\UserRole;
use App\Models\MediaImport;
use App\Models\Setting;
use App\Models\StudyImage;
use App\Support\Zip\ZipLimitExceeded;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\Feature\Concerns\ForgesZips;
use Tests\TestCase;

/**
 * Revisión de seguridad 2.0, B1 y P1: el tope de lo descomprimido se cobra sobre los bytes que de verdad salen
 * del ZIP, no sobre lo que declara (que se puede forjar). Antes del arreglo un ZIP de menos de 1 MB dejaba 40 MB
 * en disco. Datos ficticios (solo ceros).
 */
class ZipDescompresionTest extends TestCase
{
    use BuildsBranchFixtures;
    use ForgesZips;
    use RefreshDatabase;

    /** @var list<string> carpetas reales de storage que se limpian al terminar */
    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Setting::flushCache();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $dir) {
            File::deleteDirectory($dir);
        }
        parent::tearDown();
    }

    private function sendChunk(int $importId, int $index, string $bytes)
    {
        return $this->post("/medios/importar/{$importId}/parte", [
            'index' => $index, 'offset' => 0, 'path' => 'CD/f'.$index,
            'chunk' => UploadedFile::fake()->createWithContent('parte', $bytes),
        ], ['Accept' => 'application/json']);
    }

    private function importDir(int $id): string
    {
        return Storage::disk('local')->path(MediaImport::find($id)->workDir());
    }

    public function test_b1_zip_forjado_se_corta_en_el_tope_real_y_no_deja_nada_en_disco(): void
    {
        // Tope: 1 MB subido, 2 MB descomprimidos por importación.
        config(['medios.import.max_mb' => 1]);
        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main));
        $zip = $this->forgedZip([['IM0001', 40 * 1024 * 1024, 1000]]); // 40 MB reales, 1000 bytes declarados
        $this->assertLessThan(1024 * 1024, strlen($zip));

        $id = $this->postJson('/medios/importar')->assertCreated()->json('import.id');
        $this->sendChunk($id, 0, $zip)->assertOk();
        $this->postJson("/medios/importar/{$id}/analizar")
            ->assertStatus(422)->assertJsonPath('message', 'El ZIP descomprimido rebasa el tamaño permitido.');

        // Nada se queda: ni lo descomprimido ni el ZIP. La importación queda con error y en cero.
        $this->assertSame(0, $this->bytesUnder($this->importDir($id)));
        $import = MediaImport::find($id);
        $this->assertSame(MediaImport::FAILED, $import->status);
        $this->assertSame(0, (int) $import->bytes);
        // No se puede reintentar sobre los restos.
        $this->postJson("/medios/importar/{$id}/analizar")->assertStatus(422);
    }

    public function test_b1_variantes_varios_zip_suman_contra_un_solo_presupuesto_y_tope_de_entradas(): void
    {
        config(['medios.import.max_mb' => 1]);
        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main));

        // Dos ZIP honestos de 1.5 MB descomprimidos cada uno: cada uno cabe en 2 MB, juntos no.
        $id = $this->postJson('/medios/importar')->assertCreated()->json('import.id');
        $this->sendChunk($id, 0, $this->forgedZip([['A', 1536 * 1024]]))->assertOk();
        $this->sendChunk($id, 1, $this->forgedZip([['B', 1536 * 1024]]))->assertOk();
        $this->postJson("/medios/importar/{$id}/analizar")->assertStatus(422);
        $this->assertSame(0, $this->bytesUnder($this->importDir($id)));

        // Muchas entradas: el tope de archivos también corta (antes se saltaban en silencio).
        config(['medios.import.max_files' => 3]);
        $id = $this->postJson('/medios/importar')->assertCreated()->json('import.id');
        $this->sendChunk($id, 0, $this->forgedZip([['a', 10], ['b', 10], ['c', 10], ['d', 10]]))->assertOk();
        $this->postJson("/medios/importar/{$id}/analizar")->assertStatus(422)->assertJsonPath('message', 'El ZIP trae demasiados archivos.');
        $this->assertSame(0, $this->bytesUnder($this->importDir($id)));

        // Nombres con ruta («../») nunca salen de la carpeta: el destino lo pone el importador.
        config(['medios.import.max_files' => 20000]);
        $id = $this->postJson('/medios/importar')->assertCreated()->json('import.id');
        $this->sendChunk($id, 0, $this->forgedZip([['../../../fuera.dcm', 100]]))->assertOk();
        $this->postJson("/medios/importar/{$id}/analizar");
        $this->assertFileDoesNotExist(Storage::disk('local')->path('fuera.dcm'));
        $this->assertFileDoesNotExist(dirname($this->importDir($id), 3).'/fuera.dcm');
    }

    public function test_b1_sin_espacio_libre_no_se_descomprime(): void
    {
        config(['medios.import.max_mb' => 1]);
        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main));
        $id = $this->postJson('/medios/importar')->assertCreated()->json('import.id');
        $this->sendChunk($id, 0, $this->forgedZip([['IM1', 1000]]))->assertOk();

        // La reserva de disco no se toca: con «menos libre que la reserva» no se abre el ZIP.
        config(['medios.min_free_mb' => PHP_INT_MAX >> 21]);
        $this->postJson("/medios/importar/{$id}/analizar")->assertStatus(422)
            ->assertJsonPath('message', 'El servidor no tiene espacio libre suficiente; intenta más tarde.');
        $this->assertSame(MediaImport::UPLOADING, MediaImport::find($id)->status, 'es pasajero: se puede reintentar');
    }

    /** P1: el ZIP DICOM de un estudio se abría con extractTo, sin tope. */
    public function test_p1_zip_dicom_del_estudio_no_se_descomprime_sin_tope(): void
    {
        config(['medios.zip.min_mb' => 1, 'medios.zip.max_ratio' => 20]);
        $study = $this->studyIn($this->main);
        Storage::disk('local')->put('dicom/bomba.zip', $this->forgedZip([['IM0001.dcm', 40 * 1024 * 1024, 1000]]));
        $img = StudyImage::create(['study_id' => $study->id, 'status' => 'ready', 'disk' => 'local', 'zip_path' => 'dicom/bomba.zip']);
        $cache = storage_path('app/private/dicom-cache/'.$img->id);
        File::deleteDirectory($cache);
        $this->cleanup[] = $cache;

        // Por la puerta del visor (launch), con un usuario que puede abrirlo.
        $this->actingAs($this->staff(UserRole::MEDICO, $this->main));
        $this->getJson("/api/dicomweb/launch/{$img->id}")->assertNotFound();
        $this->assertLessThan(1024 * 1024 + 1, $this->bytesUnder($cache.'/files'));
        $this->assertFileExists($cache.'/rechazado.txt');
        $this->assertFileDoesNotExist(storage_path("app/private/dicom-cache/tmp-{$img->id}.zip"));

        // Segunda vez: se rechaza sin volver a descomprimir.
        $this->expectException(ZipLimitExceeded::class);
        app(LocalDicomService::class)->resolveStudy("LOCAL-{$img->id}");
    }

    public function test_p1_zip_dicom_honesto_dentro_del_tope_se_sigue_abriendo(): void
    {
        $this->assertSame(64 * 1024 * 1024, LocalDicomService::expansionBudget(1000));
        $this->assertSame(200 * 1024 * 1024, LocalDicomService::expansionBudget(10 * 1024 * 1024));
        $this->assertSame(4096 * 1024 * 1024, LocalDicomService::expansionBudget(1024 * 1024 * 1024));
    }

    /** P1, otra puerta: las miniaturas al subir leían cada entrada completa a memoria. */
    public function test_p1_miniaturas_leen_cada_entrada_con_tope(): void
    {
        config(['medios.zip.max_entry_mb' => 1]);
        $zipPath = sys_get_temp_dir().'/p1-'.uniqid().'.zip';
        // Declarado con su tamaño real: getFromIndex sin tope reserva lo declarado y lo lee entero a memoria.
        file_put_contents($zipPath, $this->forgedZip([['IM0001', 60 * 1024 * 1024]]));
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $method = new \ReflectionMethod(DicomImageService::class, 'extractSlices');
        [$pngs, $modality] = $method->invoke(app(DicomImageService::class), $zipPath, 'local', 'prueba');
        @unlink($zipPath);

        $this->assertSame([], $pngs);
        $this->assertNull($modality);
        $this->assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $before, 'la entrada de 60 MB no se cargó a memoria');
    }
}

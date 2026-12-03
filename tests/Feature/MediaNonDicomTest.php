<?php

namespace Tests\Feature;

use App\Domain\Media\NonDicom\Encapsulator;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\ClinicalFile;
use App\Models\DicomEncapsulation;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\Feature\Concerns\MakesDicomMedia;
use Tests\TestCase;

/**
 * Objetos no DICOM al estándar (cédula 5) y el informe al PACS (cédula 52): PDF, imagen y video llevados a
 * DICOM con DCMTK (dcmencap/pdf2dcm, img2dcm, dump2dcm), ligados al paciente y al estudio, y enviados por
 * C-STORE a un storescp real. Manual (pantalla) y por integración (rad:no-dicom). Todo ficticio.
 */
class MediaNonDicomTest extends TestCase
{
    use BuildsPortalFixtures;
    use MakesDicomMedia;
    use RefreshDatabase;

    private string $received;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Setting::flushCache();
        $this->setUpDicomMedia();
        $this->setUpPortalFixtures();
        [, $this->received] = $this->startStoreScp();
    }

    private function onlyReceived(): string
    {
        $files = $this->received($this->received);
        $this->assertCount(1, $files);

        return $files[0];
    }

    public function test_orden_en_pdf_del_estudio_queda_en_el_mismo_estudio_del_pacs(): void
    {
        Storage::fake(config('filesystems.uploads_disk'));
        $patient = $this->patient(['first_name' => 'Ana', 'paternal_last_name' => 'Prueba', 'maternal_last_name' => 'Adjunto']);
        $study = $this->study($patient, ['pacs_study_uid' => '2.25.5150']);
        $pdf = $this->dicomTmp.'/orden.pdf';
        $this->makePdf($pdf);
        Storage::disk(config('filesystems.uploads_disk'))->put('adjuntos/orden.pdf', file_get_contents($pdf));
        $file = ClinicalFile::create(['patient_id' => $patient->id, 'study_id' => $study->id, 'kind' => ClinicalFile::KIND_SOLICITUD,
            'title' => 'Orden médica', 'file_path' => 'adjuntos/orden.pdf', 'mime' => 'application/pdf', 'size' => filesize($pdf)]);

        $this->actingAs($this->staff(UserRole::RECEPCION))
            ->postJson("/medios/adjuntos/{$file->id}/pacs")->assertCreated()->assertJsonPath('object.study_instance_uid', '2.25.5150');

        $got = $this->onlyReceived();
        $this->assertSame(Encapsulator::SOP_PDF, $this->dicomTag($got, '0008,0016'));
        $this->assertSame((string) $patient->id, $this->dicomTag($got, '0010,0020'));
        $this->assertSame('Prueba Adjunto^Ana', $this->dicomTag($got, '0010,0010'));
        $this->assertSame('2.25.5150', $this->dicomTag($got, '0020,000D'));
        $this->assertSame((string) $study->id, $this->dicomTag($got, '0008,0050'));
        $this->assertSame('Orden médica', $this->dicomTag($got, '0042,0010'));
        // El PDF dentro del DICOM es el original, byte por byte.
        $out = $this->dicomTmp.'/vuelta.pdf';
        $this->dcmtk(['dcm2pdf', $got, $out]);
        $this->assertSame(hash_file('sha256', $pdf), hash_file('sha256', $out));

        $row = DicomEncapsulation::sole();
        $this->assertSame(['solicitud', 'enviado', 'DOC', hash_file('sha256', $pdf)], [$row->source, $row->status, $row->modality, $row->sha256]);
        $this->assertTrue(AuditLog::where('action', 'PACS_NON_DICOM_STORE')->where('study_id', $study->id)->exists());
    }

    public function test_imagen_png_y_video_al_estudio_desde_la_pantalla(): void
    {
        $patient = $this->patient();
        $study = $this->study($patient);
        $this->actingAs($this->staff(UserRole::TECNICO));

        $png = $this->dicomTmp.'/foto.png';
        $this->makePng($png, 300, 200);
        $this->post("/medios/estudios/{$study->id}/objeto", ['title' => 'Foto de la lesión',
            'file' => new UploadedFile($png, 'foto.png', 'image/png', null, true)], ['Accept' => 'application/json'])->assertCreated();
        $got = $this->onlyReceived();
        $this->assertSame(Encapsulator::SOP_SC, $this->dicomTag($got, '0008,0016'));
        $this->assertSame('300', $this->dicomTag($got, '0028,0011'));
        $first = DicomEncapsulation::sole();

        if (! is_executable((string) config('medios.ffmpeg'))) {
            $this->markTestIncomplete('Sin ffmpeg no se prueba el video.');
        }
        File::delete($got);
        $mp4 = $this->dicomTmp.'/video.mp4';
        $this->dcmtkFree([(string) config('medios.ffmpeg'), '-loglevel', 'error', '-f', 'lavfi', '-i', 'testsrc=size=320x240:rate=25:duration=1', '-pix_fmt', 'yuv420p', $mp4]);
        $this->post("/medios/estudios/{$study->id}/objeto", ['title' => 'Video de la maniobra',
            'file' => new UploadedFile($mp4, 'video.mp4', 'video/mp4', null, true)], ['Accept' => 'application/json'])->assertCreated();
        $got = $this->onlyReceived();
        $this->assertSame(Encapsulator::SOP_VIDEO, $this->dicomTag($got, '0008,0016'));
        $this->assertSame(Encapsulator::TS_H264, $this->dicomTag($got, '0002,0010'));
        $this->assertSame('25', $this->dicomTag($got, '0028,0008')); // cuadros
        $this->assertSame((string) $patient->id, $this->dicomTag($got, '0010,0020'));
        // Sin estudio ligado en el PACS, los objetos del mismo folio comparten StudyInstanceUID.
        $this->assertSame($first->study_instance_uid, $this->dicomTag($got, '0020,000D'));
    }

    public function test_informe_aprobado_al_pacs_y_sin_aprobado_no(): void
    {
        $patient = $this->patient();
        $study = $this->study($patient, ['pacs_study_uid' => '2.25.6160']);
        $this->actingAs($medico = $this->staff(UserRole::MEDICO));
        $this->postJson("/medios/estudios/{$study->id}/informe-pacs")->assertStatus(422);

        $this->approvedReport($study);
        $this->postJson("/medios/estudios/{$study->id}/informe-pacs")->assertCreated();
        $got = $this->onlyReceived();
        $this->assertSame(Encapsulator::SOP_PDF, $this->dicomTag($got, '0008,0016'));
        $this->assertSame('2.25.6160', $this->dicomTag($got, '0020,000D'));
        $this->assertSame('informe', DicomEncapsulation::sole()->source);
    }

    public function test_el_medico_referente_y_quien_no_ve_el_adjunto_no_envian(): void
    {
        $patient = $this->patient();
        $study = $this->study($patient);
        $file = ClinicalFile::create(['patient_id' => $patient->id, 'study_id' => $study->id, 'kind' => 'otro',
            'title' => 'Nota', 'file_path' => 'x.pdf', 'mime' => 'application/pdf', 'size' => 10]);
        $this->actingAs($this->staff(UserRole::DOCTOR))->postJson("/medios/adjuntos/{$file->id}/pacs")->assertForbidden();
        $this->actingAs($this->staff(UserRole::DOCTOR))->postJson("/medios/estudios/{$study->id}/informe-pacs")->assertForbidden();
        // El médico radiólogo ve imágenes pero no el expediente general.
        $this->actingAs($this->staff(UserRole::MEDICO))->postJson("/medios/adjuntos/{$file->id}/pacs")->assertForbidden();
        $this->assertSame(0, DicomEncapsulation::count());
    }

    public function test_integracion_por_carpeta_de_entrada(): void
    {
        $patient = $this->patient();
        $study = $this->study($patient);
        $inbox = $this->dicomTmp.'/entrada';
        File::ensureDirectoryExists($inbox);
        $this->makeJpeg($inbox.'/ecg-001.jpg', 400, 300);
        file_put_contents($inbox.'/ecg-001.json', json_encode(['study_id' => $study->id, 'title' => 'Trazo de ECG']));
        file_put_contents($inbox.'/huerfano.json', json_encode(['study_id' => $study->id]));

        $this->artisan('rad:no-dicom', ['--entrada' => $inbox])->expectsOutputToContain('entrada_ok=1 entrada_error=1')->assertSuccessful();

        $got = $this->onlyReceived();
        $this->assertSame(Encapsulator::SOP_SC, $this->dicomTag($got, '0008,0016'));
        $this->assertSame((string) $study->id, $this->dicomTag($got, '0008,0050'));
        $this->assertFileExists($inbox.'/procesados/ecg-001.jpg');
        $this->assertFileExists($inbox.'/errores/huerfano.err');
        $this->assertSame('integracion', DicomEncapsulation::sole()->source);
    }

    public function test_sin_destino_dicom_no_se_envia_nada(): void
    {
        config(['medios.store.host' => null]);
        $patient = $this->patient();
        $study = $this->study($patient);
        $this->approvedReport($study);
        $this->actingAs($this->staff(UserRole::ADMIN))->postJson("/medios/estudios/{$study->id}/informe-pacs")
            ->assertStatus(422)->assertJsonPath('message', 'No hay destino DICOM para escribir en el PACS (PACS_STORE_HOST).');
        $this->artisan('rad:no-dicom')->assertFailed();
    }

    private function dcmtkFree(array $cmd): void
    {
        $p = new Process($cmd);
        $p->run();
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());
    }
}

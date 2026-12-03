<?php

namespace Tests\Feature;

use App\Domain\Media\Disc\DiscBuilder;
use App\Domain\Media\Disc\DiscJobProcessor;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\DiscJob;
use App\Models\PacsStudy;
use App\Models\Setting;
use App\Models\Study;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\Feature\Concerns\FakesOrthanc;
use Tests\Feature\Concerns\MakesDicomMedia;
use Tests\TestCase;

/**
 * Grabado de discos DICOM (cédula 47-53) con DCMTK real: DICOMDIR con dcmmkdir, vistas en baja y completa con
 * dcm2img, informe aprobado en PDF y encapsulado, visor que abre desde el disco, ISO 9660 con hdiutil y la
 * carpeta vigilada del robot. Orthanc simulado solo en la descarga del ZIP; todo ficticio.
 */
class MediaDiscTest extends TestCase
{
    use BuildsPortalFixtures;
    use FakesOrthanc;
    use MakesDicomMedia;
    use RefreshDatabase;

    /** @var array<string, string> orthanc_id → ruta del ZIP que devuelve /archive */
    private array $archives = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Setting::flushCache();
        $this->setUpDicomMedia();
        $this->setUpPortalFixtures();
        config([
            'services.pacs.base_url' => 'http://127.0.0.1:8042',
            'services.pacs.user' => 'app-lectura',
            'services.pacs.password' => 'orthanc-secreto-de-prueba',
            'medios.disc.disk' => 'local',
            'medios.disc.publisher' => 'descarga',
        ]);
        Storage::fake('local');
        Http::fake(function (HttpRequest $r) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            if ($r->method() === 'GET' && preg_match('#^/studies/([0-9a-f-]+)/archive$#', $path, $m)) {
                return isset($this->archives[$m[1]])
                    ? Http::response(file_get_contents($this->archives[$m[1]]), 200, ['Content-Type' => 'application/zip'])
                    : Http::response('', 404);
            }

            return $this->orthancRespond($r);
        });
    }

    /** Paciente con un estudio de TC ligado en el PACS (2 series de TC + 1 foto JPEG) e informe aprobado. */
    private function patientWithCt(): array
    {
        $patient = $this->patient(['first_name' => 'Lucía', 'paternal_last_name' => 'Prueba', 'maternal_last_name' => 'Disco']);
        $ct = $this->studyTypeFor('CT', 'Tomografía de cráneo');
        $study = $this->appStudy($patient, '2026-03-10', [$ct]);
        $this->approvedReport($study);
        $uid = '2.25.'.random_int(100000000, 999999999);
        $orthancId = $this->orthancStudy(['uid' => $uid, 'patient_id' => (string) $patient->id, 'name' => 'PRUEBA DISCO^LUCIA',
            'date' => '20260310', 'modalities' => ['CT'], 'description' => 'TC CRANEO']);
        $this->artisan('rad:pacs-ligar')->assertSuccessful();
        $this->assertSame([$uid], $study->fresh()->pacsUids());

        $o = ['patient_id' => (string) $patient->id, 'name' => 'PRUEBA DISCO^LUCIA', 'study' => $uid];
        $files = [];
        foreach ([1, 2] as $s) {
            foreach ([1, 2, 3] as $i) {
                $f = "{$this->dicomTmp}/ct{$s}{$i}.dcm";
                $this->makeCtSlice($f, $o + ['series' => "{$uid}.{$s}", 'series_number' => $s, 'instance' => $i, 'rows' => 512]);
                $files["PRUEBA/TC/S{$s}/IM{$i}.dcm"] = $f;
            }
        }
        $jpg = "{$this->dicomTmp}/foto.dcm";
        $this->makeJpegInstance($jpg, $o + ['series' => "{$uid}.9"]);
        $files['PRUEBA/OT/IM1.dcm'] = $jpg;
        $files['LEEME.txt'] = tap("{$this->dicomTmp}/leeme.txt", fn ($p) => file_put_contents($p, 'no es DICOM'));
        $this->archives[$orthancId] = $this->zipOf($files);

        return [$patient, $study->fresh(), $uid];
    }

    public function test_el_disco_trae_dicomdir_visor_baja_y_completa_e_informe(): void
    {
        [$patient, $study, $uid] = $this->patientWithCt();
        $job = DiscJob::create([
            'uuid' => (string) Str::uuid(), 'patient_id' => $patient->id, 'status' => DiscJob::BUILDING, 'publisher' => 'descarga',
            'pacs_study_ids' => PacsStudy::where('study_instance_uid', $uid)->pluck('id')->all(), 'report_study_ids' => [$study->id],
        ]);

        $built = app(DiscBuilder::class)->build($job, makeIso: PHP_OS_FAMILY === 'Darwin');
        $root = $built['staging'];

        // DICOMDIR real: 6 cortes de TC + 1 foto + 1 informe encapsulado, nombres ISO 9660.
        $this->assertFileExists("{$root}/DICOMDIR");
        $dump = $this->dcmtk(['dcmdump', '-q', "{$root}/DICOMDIR"]);
        $this->assertSame(8, preg_match_all('/ReferencedFileID/', $dump));
        // El informe entra al MISMO estudio (StudyInstanceUID del PACS): un solo registro STUDY.
        $this->assertSame(1, substr_count($dump, '[STUDY'));
        $this->assertStringContainsString('ENCAP DOC', $dump);
        $this->assertStringContainsString('[DISCO_'.str_pad((string) $job->id, 6, '0', STR_PAD_LEFT).']', $dump); // FileSetID
        $this->assertFileExists("{$root}/DICOM/ST000001/SE000001/IM000001");
        foreach (File::allFiles("{$root}/DICOM") as $f) {
            $this->assertMatchesRegularExpression('#^DICOM(/[A-Z0-9_]{1,8})+$#', substr($f->getPathname(), strlen($root) + 1));
        }
        $this->assertSame(7, $built['instances']);
        $this->assertSame(1, $built['reports']);

        // Visor: abre desde el disco, con cada imagen en baja (JPEG 256 px) y completa (PNG 512x512 sin pérdida).
        foreach (['INDEX.HTM', 'README.TXT', 'AUTORUN.INF', 'IHE_PDI/INDEX.HTM', 'IHE_PDI/VIEWER.JS', 'IHE_PDI/VIEWER.CSS', 'IHE_PDI/DATA.JS', 'IHE_PDI/INFORMES/INF00001.PDF'] as $f) {
            $this->assertFileExists("{$root}/{$f}");
        }
        $data = json_decode(substr(trim(file_get_contents("{$root}/IHE_PDI/DATA.JS")), strlen('window.DISC = '), -1), true);
        $this->assertSame('Lucía Prueba Disco', $data['patient']['name']);
        $this->assertCount(1, $data['studies']);
        $series = $data['studies'][0]['series'];
        $this->assertCount(3, $series); // dos de TC y la foto
        $first = $series[0]['images'][0];
        $this->assertSame([512, 512], array_slice(getimagesize("{$root}/IHE_PDI/{$first['full']}"), 0, 2));
        $this->assertSame(256, getimagesize("{$root}/IHE_PDI/{$first['thumb']}")[0]);
        $this->assertSame('image/png', getimagesize("{$root}/IHE_PDI/{$first['full']}")['mime']);
        $this->assertSame('INFORMES/INF00001.PDF', $data['studies'][0]['reports'][0]['file']);
        $this->assertStringStartsWith('%PDF', file_get_contents("{$root}/IHE_PDI/INFORMES/INF00001.PDF"));
        $this->assertStringContainsString('shellexecute=INDEX.HTM', file_get_contents("{$root}/AUTORUN.INF"));
        // El visor no pide nada a la red.
        $this->assertDoesNotMatchRegularExpression('#https?://#', file_get_contents("{$root}/IHE_PDI/VIEWER.JS").file_get_contents("{$root}/IHE_PDI/INDEX.HTM"));

        if (PHP_OS_FAMILY === 'Darwin') {
            $iso = file_get_contents($built['iso'], false, null, 32769, 5);
            $this->assertSame('CD001', $iso, 'La imagen es ISO 9660');
        }
    }

    public function test_pedir_disco_desde_el_navegador_lo_arma_y_se_descarga_la_iso(): void
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            $this->markTestSkipped('La ISO se arma con hdiutil (macOS).');
        }
        [$patient, , $uid] = $this->patientWithCt();
        $tecnico = $this->staff(UserRole::TECNICO);

        $this->actingAs($tecnico)->postJson('/medios/discos', ['patient_id' => $patient->id, 'uids' => [$uid]])
            ->assertCreated()->assertJsonPath('job.status', DiscJob::PENDING);
        // La respuesta ya salió; el armado corre al terminar la petición (afterResponse).
        $job = DiscJob::firstOrFail();
        $job->status === DiscJob::PENDING && app(DiscJobProcessor::class)->process($job);
        $job->refresh();

        $this->assertSame(DiscJob::READY, $job->status, (string) $job->error);
        $this->assertSame(1, $job->reports_count);
        $this->getJson("/medios/discos/{$job->id}")->assertOk()->assertJsonPath('job.download_url', route('medios.discos.iso', $job));
        $res = $this->get("/medios/discos/{$job->id}/iso")->assertOk();
        $this->assertSame('CD001', substr(file_get_contents($res->baseResponse->getFile()->getPathname()), 32769, 5));
        $this->assertTrue(AuditLog::where('action', 'DISC_ISO_DOWNLOAD')->where('patient_id', $patient->id)->exists());
        $this->assertTrue(AuditLog::where('action', 'DISC_JOB_REQUESTED')->exists());
        Http::assertNotSent(fn (HttpRequest $r) => $r->method() !== 'GET'); // el PACS solo se lee
    }

    public function test_pantallas_de_discos_e_importacion(): void
    {
        $this->actingAs($this->staff(UserRole::RECEPCION));
        $this->get('/medios/discos')->assertOk()->assertInertia(fn ($p) => $p->component('Medios/Discos')->where('canImport', true));
        $this->get('/medios/importar')->assertOk()->assertInertia(fn ($p) => $p->component('Medios/Importar'));
        $this->actingAs($this->staff(UserRole::MEDICO));
        $this->get('/medios/discos')->assertOk()->assertInertia(fn ($p) => $p->where('canImport', false));
        $this->get('/medios/importar')->assertForbidden();
    }

    public function test_solo_estudios_del_paciente_y_nunca_el_medico_referente(): void
    {
        [$patient, , $uid] = $this->patientWithCt();
        $otro = $this->patient(['first_name' => 'Otro']);

        $this->actingAs($this->staff(UserRole::TECNICO))
            ->postJson('/medios/discos', ['patient_id' => $otro->id, 'uids' => [$uid]])->assertForbidden();
        $this->actingAs($this->staff(UserRole::DOCTOR))
            ->postJson('/medios/discos', ['patient_id' => $patient->id, 'uids' => [$uid]])->assertForbidden();
        $this->actingAs($this->staff(UserRole::DOCTOR))->get('/medios/discos')->assertForbidden();
        $this->assertSame(0, DiscJob::count());
    }

    public function test_robot_por_carpeta_vigilada_recibe_el_trabajo_y_reporta_el_resultado(): void
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            $this->markTestSkipped('La ISO se arma con hdiutil (macOS).');
        }
        [$patient, , $uid] = $this->patientWithCt();
        $hot = $this->dicomTmp.'/robot';
        File::ensureDirectoryExists($hot);
        config(['medios.disc.publisher' => 'carpeta', 'medios.disc.hot_folder' => $hot]);

        $this->actingAs($this->staff(UserRole::ADMIN))
            ->postJson('/medios/discos', ['patient_id' => $patient->id, 'uids' => [$uid], 'copies' => 2])->assertCreated();
        $job = DiscJob::firstOrFail();
        $job->status === DiscJob::PENDING && app(DiscJobProcessor::class)->process($job);
        $job->refresh();

        $this->assertSame(DiscJob::AT_ROBOT, $job->status, (string) $job->error);
        $name = 'DISCO'.str_pad((string) $job->id, 6, '0', STR_PAD_LEFT);
        $jobFile = file_get_contents("{$hot}/{$name}.JOB");
        $this->assertStringContainsString("JOB_ID={$name}", $jobFile);
        $this->assertStringContainsString('COPIES=2', $jobFile);
        $this->assertStringContainsString('LABEL_PATIENT=Lucía Prueba Disco', $jobFile);
        $this->assertMatchesRegularExpression('/^IMAGE=.+\.ISO\r$/m', $jobFile);
        $this->assertFileExists("{$hot}/{$name}/{$job->volume_label}.ISO");

        // El robot termina: .DON → «Grabada». Otro con .ERR → error con el motivo.
        file_put_contents("{$hot}/{$name}.DON", '');
        $this->artisan('rad:discos')->assertSuccessful();
        $this->assertSame(DiscJob::BURNED, $job->fresh()->status);

        $failed = $job->replicate()->fill(['uuid' => (string) Str::uuid(), 'status' => DiscJob::AT_ROBOT, 'robot_job' => 'DISCO999999']);
        $failed->save();
        file_put_contents("{$hot}/DISCO999999.ERR", 'Sin discos en la bandeja');
        app(DiscJobProcessor::class)->pollRobots();
        $this->assertSame(DiscJob::FAILED, $failed->fresh()->status);
        $this->assertStringContainsString('Sin discos en la bandeja', $failed->fresh()->error);
    }

    public function test_un_disco_que_falla_queda_con_error_y_se_reintenta(): void
    {
        [$patient, , $uid] = $this->patientWithCt();
        $this->archives = []; // el PACS no devuelve el estudio
        $this->actingAs($this->staff(UserRole::ADMIN))
            ->postJson('/medios/discos', ['patient_id' => $patient->id, 'uids' => [$uid]])->assertCreated();
        $job = DiscJob::firstOrFail();
        $job->status === DiscJob::PENDING && app(DiscJobProcessor::class)->process($job);
        $this->assertSame(DiscJob::FAILED, $job->fresh()->status);
        $this->assertStringContainsString('404', $job->fresh()->error);

        $this->post("/medios/discos/{$job->id}/reintentar")->assertRedirect();
        $this->assertContains($job->fresh()->status, [DiscJob::PENDING, DiscJob::FAILED]);
    }
}

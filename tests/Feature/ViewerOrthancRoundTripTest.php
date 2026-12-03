<?php

namespace Tests\Feature;

use App\Domain\Pacs\Viewer\DicomUid;
use App\Domain\Pacs\Viewer\DicomXml;
use App\Enums\UserRole;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\TestCase;

/**
 * Ida y vuelta REAL del numeral 176 contra un Orthanc de pruebas: se sube una TC ficticia, el visor guarda un GSPS
 * y un KO (DCMTK), Orthanc los archiva en el mismo estudio y el visor los relee. Solo corre si se indica el Orthanc:
 *
 *   ORTHANC_PRUEBAS_URL=http://127.0.0.1:18042 \
 *   ORTHANC_PRUEBAS_LECTURA=app-lectura:lectura-local ORTHANC_PRUEBAS_ESCRITURA=visor-escritura:escritura-local \
 *   php -d opcache.enable_cli=0 vendor/bin/phpunit --no-progress tests/Feature/ViewerOrthancRoundTripTest.php
 *
 * Nunca apuntar a un PACS con pacientes: escribe objetos nuevos (UID nuevos en cada corrida) y no borra nada.
 */
class ViewerOrthancRoundTripTest extends TestCase
{
    use BuildsPortalFixtures;
    use RefreshDatabase;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->url = rtrim((string) getenv('ORTHANC_PRUEBAS_URL'), '/');
        if ($this->url === '' || ! is_executable('/opt/homebrew/bin/xml2dcm')) {
            $this->markTestSkipped('Sin ORTHANC_PRUEBAS_URL o sin DCMTK: la ida y vuelta real no corre.');
        }
        [$ru, $rp] = explode(':', (string) getenv('ORTHANC_PRUEBAS_LECTURA'), 2) + [1 => ''];
        [$wu, $wp] = explode(':', (string) getenv('ORTHANC_PRUEBAS_ESCRITURA'), 2) + [1 => ''];
        config([
            'viewer.dcmtk_bin' => '/opt/homebrew/bin',
            'services.pacs.base_url' => $this->url,
            'services.pacs.user' => $ru,
            'services.pacs.password' => $rp,
            'viewer.pacs_write.user' => $wu,
            'viewer.pacs_write.password' => $wp,
        ]);
        $this->withoutVite();
        Setting::flushCache();
        $this->setUpPortalFixtures();
    }

    public function test_gsps_y_ko_se_archivan_en_orthanc_y_se_releen(): void
    {
        $study = DicomUid::make();
        $series = DicomUid::make();
        $sop = DicomUid::make();
        $this->uploadCt($study, $series, $sop);

        $patient = $this->patient(['first_name' => 'Fantoma', 'paternal_last_name' => 'Orthanc']);
        $this->study($patient, ['pacs_study_uid' => $study]);
        $this->actingAs($this->staff(UserRole::MEDICO));

        $img = ['series' => $series, 'sop' => $sop, 'sopClass' => '1.2.840.10008.5.1.4.1.1.2', 'rows' => 16, 'columns' => 16, 'pixel_spacing' => [1.0, 1.0]];
        $this->postJson('/api/viewer/presentation-states', [
            'study_uid' => $study, 'label' => 'Prueba Orthanc', 'images' => [$img],
            'voi' => ['window' => 400, 'center' => 40],
            'annotations' => [
                ['tool' => 'EllipticalROI', 'sop' => $sop, 'points' => [[8, 12], [8, 4], [5, 8], [11, 8]], 'style' => ['color' => '#ff3030', 'lineWidth' => 2]],
                ['tool' => 'ArrowAnnotate', 'sop' => $sop, 'points' => [[4, 4], [10, 2]], 'text' => 'Nódulo'],
            ],
        ])->assertCreated()->assertJsonPath('stored_in', 'pacs');
        $this->postJson('/api/viewer/key-objects', ['study_uid' => $study, 'description' => 'Imagen clave de prueba', 'images' => [$img]])
            ->assertCreated()->assertJsonPath('stored_in', 'pacs');

        // Orthanc los archivó como series PR y KO del mismo estudio.
        $mods = collect(Http::withBasicAuth(config('services.pacs.user'), config('services.pacs.password'))
            ->post($this->url.'/tools/find', ['Level' => 'Series', 'Expand' => true, 'Query' => ['StudyInstanceUID' => $study]])->json())
            ->pluck('MainDicomTags.Modality')->sort()->values()->all();
        $this->assertSame(['CT', 'KO', 'PR'], $mods);

        // El visor los relee de Orthanc.
        $objects = collect($this->getJson('/api/viewer/objects?study='.$study)->assertOk()->json('objects'));
        $pr = $objects->firstWhere('type', 'PR');
        $ko = $objects->firstWhere('type', 'KO');
        $this->assertSame('PRUEBA ORTHANC', $pr['label']);
        $byTool = collect($pr['graphics'])->keyBy('tool');
        $this->assertSame([[8, 12], [8, 4], [5, 8], [11, 8]], $byTool['EllipticalROI']['points']);
        $this->assertSame('#ff3030', $byTool['EllipticalROI']['style']['color']);
        $this->assertSame('Nódulo', $byTool['ArrowAnnotate']['text']);
        $this->assertSame('Imagen clave de prueba', $ko['description']);
        $this->assertSame($sop, $ko['images'][0]['sop']);
    }

    /** TC ficticia de 16 x 16 creada con xml2dcm y subida con el usuario de escritura. */
    private function uploadCt(string $study, string $series, string $sop): void
    {
        $x = new DicomXml;
        $r = $x->root();
        foreach ([
            ['0008,0016', 'UI', '1.2.840.10008.5.1.4.1.1.2'], ['0008,0018', 'UI', $sop], ['0008,0020', 'DA', '20261101'],
            ['0008,0060', 'CS', 'CT'], ['0010,0010', 'PN', 'PRUEBA^ORTHANC'], ['0010,0020', 'LO', 'FANT-ORTHANC'],
            ['0020,000d', 'UI', $study], ['0020,000e', 'UI', $series], ['0020,0013', 'IS', 1],
            ['0020,0032', 'DS', [0, 0, 0]], ['0020,0037', 'DS', [1, 0, 0, 0, 1, 0]], ['0028,0002', 'US', 1],
            ['0028,0004', 'CS', 'MONOCHROME2'], ['0028,0010', 'US', 16], ['0028,0011', 'US', 16], ['0028,0030', 'DS', [1, 1]],
            ['0028,0100', 'US', 16], ['0028,0101', 'US', 12], ['0028,0102', 'US', 11], ['0028,0103', 'US', 0],
            ['0028,1052', 'DS', -1024], ['0028,1053', 'DS', 1],
        ] as [$tag, $vr, $value]) {
            $x->el($r, $tag, $vr, $value);
        }
        $x->el($r, '7fe0,0010', 'OW', base64_encode(str_repeat(pack('v', 1064), 256)))->setAttribute('binary', 'base64');
        $dir = storage_path('framework/testing/orthanc-'.uniqid());
        @mkdir($dir, 0777, true);
        $x->save($dir.'/ct.xml');
        exec('/opt/homebrew/bin/xml2dcm '.escapeshellarg($dir.'/ct.xml').' '.escapeshellarg($dir.'/ct.dcm'), $out, $code);
        $this->assertSame(0, $code);
        $resp = Http::withBasicAuth(config('viewer.pacs_write.user'), config('viewer.pacs_write.password'))
            ->withBody((string) file_get_contents($dir.'/ct.dcm'), 'application/dicom')->post($this->url.'/instances');
        \Illuminate\Support\Facades\File::deleteDirectory($dir);
        $this->assertTrue($resp->successful(), 'Orthanc no aceptó la TC de prueba: '.$resp->status());
    }
}

<?php

namespace Tests\Feature\Seguridad;

use App\Domain\Pacs\Viewer\ViewerStudy;
use App\Enums\UserRole;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Revisión de seguridad del 23-nov, hallazgo 1: el acceso temporal «solo permite ver el estudio y sus imágenes»
 * (manual, «Accesos temporales»; matriz 2, renglón 15), pero las escrituras del visor pasaban por
 * ViewerStudy::allows, que suma ese acceso. Con un acceso de solo ver, un técnico de otra sede guardaba capturas
 * secundarias en el estudio. Ahora las escrituras (GSPS, KO y capturas) piden ViewerStudy::allowsWrite, la misma
 * sede sin el acceso temporal; la lectura no cambia. Datos ficticios.
 */
class VisorAccesoTemporalSoloLecturaTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private const STUDY_UID = '1.2.826.0.1.3680043.10.1999.88.1';

    /** @var list<string> usuarios con los que el Orthanc simulado recibió un alta (POST /instances) */
    private array $writes = [];

    protected function setUp(): void
    {
        parent::setUp();
        Setting::flushCache();
        config([
            'viewer.dcmtk_bin' => is_executable('/opt/homebrew/bin/xml2dcm') ? '/opt/homebrew/bin' : '/usr/bin',
            'services.pacs.base_url' => 'http://127.0.0.1:8042',
            'services.pacs.user' => 'app-lectura',
            'services.pacs.password' => 'lectura-de-prueba',
            'viewer.pacs_write.user' => 'visor-escritura',
            'viewer.pacs_write.password' => 'escritura-de-prueba',
        ]);
        Http::fake(fn (HttpRequest $r) => $this->orthanc($r));
    }

    /** Orthanc simulado: el estudio existe, no tiene GSPS ni KO, y las altas se cuentan. */
    private function orthanc(HttpRequest $r)
    {
        $path = parse_url($r->url(), PHP_URL_PATH);
        if ($r->method() === 'POST' && $path === '/instances') {
            $this->writes[] = explode(':', (string) base64_decode(substr((string) ($r->header('Authorization')[0] ?? ''), 6)))[0];

            return Http::response(['ID' => 'alta-'.count($this->writes), 'Status' => 'Success'], 200);
        }
        if ($r->method() === 'POST' && $path === '/tools/find') {
            if (($r->data()['Level'] ?? '') === 'Study') {
                return Http::response([[
                    'ID' => 'estudio-88',
                    'MainDicomTags' => ['StudyDate' => '20261101', 'StudyTime' => '101500', 'AccessionNumber' => 'ACC-88', 'StudyID' => '88', 'StudyDescription' => 'RM DE PRUEBA'],
                    'PatientMainDicomTags' => ['PatientName' => 'PRUEBA^FICTICIA', 'PatientID' => 'FICT-88', 'PatientBirthDate' => '19800101', 'PatientSex' => 'O'],
                ]]);
            }

            return Http::response([]);
        }

        return Http::response('No permitido en la prueba', 405);
    }

    private function jpegDataUrl(): string
    {
        $im = imagecreatetruecolor(32, 24);
        imagefilledellipse($im, 16, 12, 20, 14, imagecolorallocate($im, 220, 220, 220));
        ob_start();
        imagejpeg($im);

        return 'data:image/jpeg;base64,'.base64_encode((string) ob_get_clean());
    }

    /** Estudio de la sede principal ligado al UID del PACS y un técnico de la otra sede con acceso de solo ver. */
    private function grantedTechnician(): array
    {
        $study = $this->studyIn($this->main);
        $study->forceFill(['pacs_study_uid' => self::STUDY_UID])->save();
        $tecnico = $this->staff(UserRole::TECNICO, $this->other);
        $this->actingAs($this->staff(UserRole::MEDICO, null))
            ->postJson("/estudios/{$study->id}/accesos", ['user_id' => $tecnico->id, 'hours' => 2, 'reason' => 'Segunda opinión'])
            ->assertCreated();

        return [$study, $tecnico->fresh()];
    }

    public function test_con_acceso_temporal_el_visor_deja_ver_pero_no_guardar_capturas_en_el_estudio(): void
    {
        [, $tecnico] = $this->grantedTechnician();

        // Ver, sí: el visor lista los objetos del estudio.
        $this->actingAs($tecnico)->getJson('/api/viewer/objects?study='.self::STUDY_UID)->assertOk();

        // Guardar capturas en el estudio, no; y al PACS no llega nada.
        $this->actingAs($tecnico)->postJson('/api/viewer/secondary-captures', [
            'study_uid' => self::STUDY_UID, 'kind' => 'digitized', 'images' => [$this->jpegDataUrl()],
        ])->assertForbidden()->assertJsonPath('message', 'Con un acceso temporal solo puedes ver este estudio.');
        $this->assertSame([], $this->writes);
    }

    public function test_quien_es_de_la_sede_del_estudio_sigue_guardando_capturas(): void
    {
        if (! is_executable(config('viewer.dcmtk_bin').'/xml2dcm')) {
            $this->markTestSkipped('DCMTK no está instalado (xml2dcm).');
        }
        $this->grantedTechnician();
        $local = $this->staff(UserRole::TECNICO, $this->main);

        $this->actingAs($local)->postJson('/api/viewer/secondary-captures', [
            'study_uid' => self::STUDY_UID, 'kind' => 'digitized', 'images' => [$this->jpegDataUrl()],
        ])->assertCreated();
        $this->assertSame(['visor-escritura'], $this->writes);
    }

    public function test_la_regla_de_escritura_del_visor_no_suma_el_acceso_temporal(): void
    {
        [, $tecnico] = $this->grantedTechnician();
        $viewer = ViewerStudy::resolve(self::STUDY_UID);

        // La misma comprobación que piden los GSPS, los KO y las capturas.
        $this->assertTrue($viewer->allows($tecnico));
        $this->assertFalse($viewer->allowsWrite($tecnico));
        $this->assertTrue($viewer->allowsWrite($this->staff(UserRole::TECNICO, $this->main)));
        $this->assertTrue($viewer->allowsWrite($this->staff(UserRole::MEDICO, null)));
        // Sin `ver-imagenes` tampoco se escribe.
        $this->assertFalse($viewer->allowsWrite($this->staff(UserRole::DEPENDENCIA, $this->main)));
    }
}

<?php

namespace Tests\Feature\Seguridad;

use App\Domain\Pacs\Viewer\LocalUidMap;
use App\Domain\Pacs\Viewer\ViewerStudy;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Setting;
use App\Models\StudyImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\Feature\Concerns\MakesDicomMedia;
use Tests\TestCase;

/**
 * Revisión de seguridad 2.0, I9 (la versión de la revisión, en la rama seguridad/revision-2-0, pasaba
 * mientras el defecto existía; esta afirma el comportamiento seguro). Datos ficticios.
 */
class UidLocalTest extends TestCase
{
    use BuildsBranchFixtures;
    use MakesDicomMedia;
    use RefreshDatabase;

    /** @var list<string> */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $dir) {
            File::deleteDirectory($dir);
        }
        parent::tearDown();
    }

    /** ZIP DICOM real (DCMTK) subido a un estudio, con el StudyInstanceUID dado. */
    private function zipStudyImage(string $studyUid): StudyImage
    {
        $study = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $slice = $this->dicomTmp.'/'.uniqid('ct', true).'.dcm';
        $this->makeCtSlice($slice, ['patient_id' => 'ZIP-1', 'name' => 'PRUEBA^ZIP', 'study' => $studyUid, 'series' => $studyUid.'.1']);
        $path = 'dicom/'.uniqid('z', true).'.zip';
        Storage::disk('local')->put($path, (string) file_get_contents($this->zipOf(['IM0001.dcm' => $slice])));
        $img = StudyImage::create(['study_id' => $study->id, 'status' => 'ready', 'disk' => 'local', 'zip_path' => $path]);
        $this->cleanup[] = storage_path('app/private/dicom-cache/'.$img->id);

        return $img;
    }

    public function test_i9_un_zip_con_el_uid_de_un_estudio_del_pacs_no_tapa_sus_imagenes(): void
    {
        $this->withoutVite();
        Setting::flushCache();
        Storage::fake('local');
        $this->setUpDicomMedia();
        $pacsUid = '2.25.900000000000000000001';
        $real = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $real->forceFill(['pacs_study_uid' => $pacsUid])->save();
        $this->actingAs($this->staff(UserRole::MEDICO, $this->main));

        // El escenario de la revisión: el ZIP trae el UID del estudio real y se abre por launch.
        $forged = $this->zipStudyImage($pacsUid);
        $this->getJson("/api/dicomweb/launch/{$forged->id}")->assertStatus(409);
        $this->assertNull(Cache::get("dicomweb.uid.{$pacsUid}"));
        $this->assertSame('pacs', ViewerStudy::resolve($pacsUid)->source);

        // Variante: una entrada de antes del arreglo en la caché tampoco tapa al PACS.
        Cache::put("dicomweb.uid.{$pacsUid}", "LOCAL-{$forged->id}", 86400);
        $this->assertSame('pacs', ViewerStudy::resolve($pacsUid)->source);
        $this->assertNull(LocalUidMap::resolve($pacsUid));

        // Variante: dos ZIP con el mismo UID (que no es del PACS): el segundo no se apropia del primero.
        $uid = '2.25.900000000000000000002';
        $first = $this->zipStudyImage($uid);
        $second = $this->zipStudyImage($uid);
        $this->getJson("/api/dicomweb/launch/{$first->id}")->assertOk()->assertJsonPath('study_instance_uid', $uid);
        $this->getJson("/api/dicomweb/launch/{$second->id}")->assertStatus(409);
        $this->assertSame("LOCAL-{$first->id}", LocalUidMap::resolve($uid));
        $this->assertSame('local', ViewerStudy::resolve($uid)->source);
    }
}

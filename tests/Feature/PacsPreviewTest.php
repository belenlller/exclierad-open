<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\PacsStudy;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\TestCase;

/**
 * Segunda matriz, renglones 11 y 23: vista previa de imágenes desde la lista. Quién la ve y quién no, y que
 * incluya los estudios del PACS vinculados a mano. Datos ficticios.
 */
class PacsPreviewTest extends TestCase
{
    use BuildsPortalFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Setting::flushCache();
        $this->setUpPortalFixtures();
    }

    public function test_miniatura_y_datos_del_estudio_con_enlaces_al_visor_y_al_expediente(): void
    {
        $patient = $this->patient(['first_name' => 'Fantoma', 'paternal_last_name' => 'Vista']);
        foreach ([['1.2.826.0.1.3680043.10.1999.91.1', '2026-11-01', 'CT\\SR'], ['1.2.826.0.1.3680043.10.1999.91.2', '2025-02-01', 'CT']] as [$uid, $date, $mod]) {
            PacsStudy::create(['orthanc_id' => 'o-'.$uid, 'study_instance_uid' => $uid, 'study_date' => $date, 'modalities' => $mod, 'state' => 'linked', 'description' => 'TC fantoma', 'series_count' => 3, 'instances_count' => 120]);
        }
        $study = $this->study($patient, ['pacs_study_uid' => '1.2.826.0.1.3680043.10.1999.91.1']);
        $this->study($patient, ['pacs_study_uid' => '1.2.826.0.1.3680043.10.1999.91.2']);

        $this->actingAs($this->staff(UserRole::MEDICO));
        $this->getJson("/imagenes/estudios/{$study->id}/vista-previa")->assertOk()
            ->assertJsonCount(1, 'entries')
            ->assertJsonPath('entries.0.modalities', ['CT'])
            ->assertJsonPath('entries.0.images', 120)
            ->assertJsonPath('patient_pacs_count', 2)
            ->assertJsonPath('viewer_url', route('imagenes.ver', $study))
            ->assertJsonPath('entries.0.thumb_url', route('imagenes.miniatura', PacsStudy::where('study_instance_uid', '1.2.826.0.1.3680043.10.1999.91.1')->first()));
    }

    public function test_sin_ver_imagenes_o_de_otra_sede_no_hay_vista_previa(): void
    {
        $patient = $this->patient();
        $study = $this->study($patient, ['pacs_study_uid' => '1.2.826.0.1.3680043.10.1999.91.3']);

        $this->actingAs($this->staff(UserRole::DOCTOR));
        $this->getJson("/imagenes/estudios/{$study->id}/vista-previa")->assertForbidden();

        // Un técnico de otra sede no ve los estudios de esta.
        $other = Branch::create(['name' => 'Sucursal Norte']);
        $tech = $this->staff(UserRole::TECNICO);
        $tech->forceFill(['branch_id' => $other->id])->save();
        $this->actingAs($tech);
        $this->getJson("/imagenes/estudios/{$study->id}/vista-previa")->assertNotFound();
    }
}

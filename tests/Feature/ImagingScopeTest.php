<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\PacsStudy;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use App\Support\ImagingScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\Feature\Concerns\FakesOrthanc;
use Tests\TestCase;

/**
 * Imágenes por sede (decisión de producto, 2026-10-24): los médicos, Admin y Dirección ven las de
 * cualquier sede; recepción, técnicos y demás puestos, solo las de su sede. Vale para el visor, el
 * expediente radiológico, el comparativo, las miniaturas y el proxy /api/dicomweb, que valida la sede del
 * estudio ligado. Abrir imágenes de otra sede queda en audit_log. Orthanc simulado; datos ficticios.
 */
class ImagingScopeTest extends TestCase
{
    use BuildsPortalFixtures;
    use FakesOrthanc;
    use RefreshDatabase;

    private Branch $norte;

    private StudyType $rm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withCredentials();
        Setting::flushCache();
        $this->setUpPortalFixtures();
        $this->setUpOrthanc();
        $this->rm = $this->studyTypeFor('RM', 'Resonancia magnética de cráneo');
        $this->branch->update(['is_main' => true]);
        $this->norte = Branch::create(['name' => 'Segunda sede de prueba']);
    }

    /** Un paciente con un estudio ligado en cada sede. @return array{0: Study, 1: Study} */
    private function linked(): array
    {
        $patient = $this->patient(['first_name' => 'Ana', 'paternal_last_name' => 'Gómez', 'birth_date' => '1980-03-15']);
        $matriz = $this->appStudy($patient, '2023-05-10', [$this->rm]);
        $norte = $this->appStudy($patient, '2024-09-02', [$this->rm], ['branch_id' => $this->norte->id]);
        $this->orthancStudy(['uid' => '1.2.7.1', 'patient_id' => (string) $patient->id, 'name' => 'GOMEZ^ANA', 'dob' => '19800315', 'date' => '20230510']);
        $this->orthancStudy(['uid' => '1.2.7.2', 'patient_id' => (string) $patient->id, 'name' => 'GOMEZ^ANA', 'dob' => '19800315', 'date' => '20240902']);
        $this->artisan('rad:pacs-ligar')->assertSuccessful();
        $this->assertSame(['1.2.7.2'], $norte->fresh()->pacsUids());

        return [$matriz->fresh(), $norte->fresh()];
    }

    private function user(UserRole $role, Branch $branch): User
    {
        return User::create(['name' => 'Usuario '.$role->name, 'email' => strtolower($role->name).'.'.Str::random(6).'@test.local',
            'password' => bcrypt('secret'), 'role' => $role->value, 'branch_id' => $branch->id]);
    }

    public function test_recepcion_solo_ve_las_imagenes_de_su_sede(): void
    {
        [$matriz, $norte] = $this->linked();
        $this->actingAs($this->user(UserRole::RECEPCION, $this->norte));

        $this->getJson("/imagenes/estudios/{$norte->id}")->assertOk();
        $this->getJson("/imagenes/estudios/{$matriz->id}")->assertNotFound();
        $this->get("/imagenes/estudios/{$matriz->id}/ver")->assertNotFound();
        $this->get(route('imagenes.comparar', ['patient' => $matriz->patient_id, 'uids' => '1.2.7.1']))->assertForbidden();
        $this->get(route('imagenes.miniatura', PacsStudy::where('study_instance_uid', '1.2.7.1')->sole()))->assertNotFound();

        // El expediente radiológico solo trae las tarjetas de su sede.
        $entries = $this->get(route('imagenes.expediente', $matriz->patient_id))->assertOk()->viewData('page')['props']['entries'];
        $this->assertSame(['1.2.7.2'], collect($entries)->pluck('uid')->all());
    }

    public function test_el_proxy_dicomweb_valida_la_sede_del_estudio_ligado(): void
    {
        $this->linked();
        $this->actingAs($this->user(UserRole::TECNICO, $this->norte));

        $this->getJson('/api/dicomweb/studies/1.2.7.2/metadata')->assertOk();
        $this->getJson('/api/dicomweb/studies/1.2.7.1/metadata')->assertForbidden();
        $this->getJson('/api/dicomweb/studies?StudyInstanceUID=1.2.7.1')->assertForbidden();
        $this->getJson('/api/dicomweb/studies?PatientID=1')->assertForbidden(); // sin UID no lista el PACS
    }

    public function test_los_medicos_ven_cualquier_sede_y_queda_en_la_bitacora(): void
    {
        [$matriz, $norte] = $this->linked();
        $medico = $this->user(UserRole::MEDICO, $this->branch);
        $this->actingAs($medico);

        $this->get("/imagenes/estudios/{$norte->id}/ver")->assertRedirect();
        $this->get("/imagenes/estudios/{$matriz->id}/ver")->assertRedirect();
        $this->get(route('imagenes.comparar', ['patient' => $matriz->patient_id, 'uids' => '1.2.7.1,1.2.7.2']))->assertRedirect();
        $this->getJson('/api/dicomweb/studies/1.2.7.2/metadata')->assertOk();
        $entries = $this->get(route('imagenes.expediente', $matriz->patient_id))->viewData('page')['props']['entries'];
        $this->assertCount(2, $entries);

        // Abrir la sede ajena (el estudio de la sucursal secundaria y el comparativo) queda registrado; la propia, no.
        $logs = AuditLog::where('action', ImagingScope::ACTION)->get();
        $this->assertCount(2, $logs);
        $this->assertSame([$this->norte->id], $logs->first()->new_values['study_branch_ids']);
        $this->assertSame('IMAGES_OTHER_BRANCH_VIEW', ImagingScope::ACTION);
    }

    public function test_admin_ve_todo(): void
    {
        [, $norte] = $this->linked();
        $this->actingAs($this->user(UserRole::ADMIN, $this->branch));

        $this->getJson("/imagenes/estudios/{$norte->id}")->assertOk();
        $this->getJson('/api/dicomweb/studies/1.2.7.2/metadata')->assertOk();
    }

    public function test_sin_estudio_ligado_manda_la_sede_del_ligado_pacs(): void
    {
        $this->orthancStudy(['uid' => '1.2.7.9', 'patient_id' => '999999', 'name' => 'SIN^LIGA', 'date' => '20230510']);
        $this->artisan('rad:pacs-ligar')->assertSuccessful();
        $pacs = PacsStudy::sole(); // sin sede: lo revisa la principal

        $this->actingAs($this->user(UserRole::RECEPCION, $this->branch));
        $this->get(route('imagenes.miniatura', $pacs))->assertOk();
        $this->actingAs($this->user(UserRole::RECEPCION, $this->norte));
        $this->get(route('imagenes.miniatura', $pacs))->assertNotFound();
    }
}

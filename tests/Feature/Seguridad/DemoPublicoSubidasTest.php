<?php

namespace Tests\Feature\Seguridad;

use App\Enums\UserRole;
use App\Models\ReportImage;
use App\Models\Setting;
use App\Models\User;
use App\Models\ViewerPreference;
use App\Support\UploadQuota;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Integración de ExclieRAD 2.0: el demo público (DEMO_PUBLICO) acota también lo que escriben en disco las ramas
 * nuevas (imágenes del editor de informes, documentos del paciente, notas de voz, catálogos CIE) y «Adjuntar
 * DICOM» (abiertos con tope desde el demo abierto; 0 los apaga). Con el demo público encendido, solo los administradores reales
 * (DEMO_PUBLICO_ADMINS) conservan los topes normales; toda otra cuenta lleva los del demo. Datos ficticios.
 */
class DemoPublicoSubidasTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.uploads_disk' => 'local', 'medios.min_free_mb' => 0]);
        Setting::flushCache();
    }

    private function png(): UploadedFile
    {
        $img = imagecreatetruecolor(40, 30);
        imagefill($img, 0, 0, imagecolorallocate($img, 20, 120, 110));
        ob_start();
        imagepng($img);

        return UploadedFile::fake()->createWithContent('clave.png', (string) ob_get_clean());
    }

    private function demo(UserRole $role)
    {
        $u = $this->user($role);
        $u->forceFill(['is_demo' => true])->save();

        return $u;
    }

    /** Administrador real de la instalación (DEMO_PUBLICO_ADMINS): fuera de los topes del demo público. */
    private function realAdmin(User $u): User
    {
        $u->forceFill(['username' => 'real.'.$u->id])->save();
        config(['demo.publico_admins' => [...(array) config('demo.publico_admins', []), $u->username]]);

        return $u;
    }

    public function test_cuota_diaria_por_cuenta_y_apagado_con_cero(): void
    {
        config(['demo.publico' => true, 'demo.publico_limites.archivos_mb_dia' => 1, 'demo.publico_limites.archivos_total_mb_dia' => 10]);
        $demo = $this->demo(UserRole::MEDICO);
        $normal = $this->realAdmin($this->user(UserRole::MEDICO));

        UploadQuota::consume($demo, UploadQuota::ARCHIVOS, 700_000);
        $this->assertSame(1048576 - 700_000, UploadQuota::remaining($demo, UploadQuota::ARCHIVOS));
        try {
            UploadQuota::consume($demo, UploadQuota::ARCHIVOS, 700_000);
            $this->fail('La segunda subida pasa del MB del día');
        } catch (HttpException $e) {
            $this->assertSame(429, $e->getStatusCode());
        }
        // Un administrador real (DEMO_PUBLICO_ADMINS) no lleva tope; sin DEMO_PUBLICO, la demo tampoco.
        UploadQuota::consume($normal, UploadQuota::ARCHIVOS, 5_000_000);
        $this->assertSame(PHP_INT_MAX, UploadQuota::remaining($normal, UploadQuota::ARCHIVOS));
        config(['demo.publico' => false]);
        UploadQuota::consume($demo, UploadQuota::ARCHIVOS, 5_000_000);

        // Demo abierto: «Adjuntar DICOM» se enciende con tope para los visitantes y se apaga con 0.
        config(['demo.publico' => true]);
        $this->assertTrue(UploadQuota::allows($demo, UploadQuota::DICOM));
        config(['demo.publico_limites.adjuntar_dicom_mb_dia' => 0]);
        $this->assertFalse(UploadQuota::allows($demo, UploadQuota::DICOM));
        $this->assertTrue(UploadQuota::allows($normal, UploadQuota::DICOM));
    }

    public function test_imagen_del_editor_cuenta_contra_el_tope_del_demo(): void
    {
        config(['demo.publico' => true, 'demo.publico_limites.archivos_mb_dia' => 0]);
        $demo = $this->demo(UserRole::MEDICO);
        $study = $this->study([$this->service('Tórax PA')], $demo);

        $this->actingAs($demo)->post(route('informes.images.store', $study->id), ['image' => $this->png()], ['Accept' => 'application/json'])
            ->assertForbidden();
        $this->assertSame(0, ReportImage::count());

        config(['demo.publico_limites.archivos_mb_dia' => 1]);
        $this->actingAs($demo)->post(route('informes.images.store', $study->id), ['image' => $this->png()], ['Accept' => 'application/json'])
            ->assertCreated();
    }

    public function test_adjuntar_dicom_apagado_para_cuentas_demo_y_normal_para_las_demas(): void
    {
        config(['demo.publico' => true, 'demo.publico_limites.adjuntar_dicom_mb_dia' => 0]);
        $demo = $this->demo(UserRole::MEDICO);
        $study = $this->study([$this->service('Tórax PA')], $demo);
        $payload = ['file_name' => 'estudio.zip', 'size_bytes' => 1000, 'total_chunks' => 1];

        $this->actingAs($demo)->postJson("/studies/{$study->id}/dicom/init", $payload)->assertForbidden();
        $this->actingAs($demo)->post("/studies/{$study->id}/dicom", ['dicom' => UploadedFile::fake()->create('e.zip', 10)], ['Accept' => 'application/json'])
            ->assertForbidden();

        // Una cuenta normal que no está en DEMO_PUBLICO_ADMINS es visitante: tampoco adjunta.
        $this->actingAs($this->user(UserRole::ADMIN))->postJson("/studies/{$study->id}/dicom/init", $payload)->assertForbidden();
        $admin = $this->realAdmin($this->user(UserRole::ADMIN));
        $this->actingAs($admin)->postJson("/studies/{$study->id}/dicom/init", $payload)->assertOk()->assertJsonStructure(['upload_uuid']);

        // Con cuota: un archivo más grande que lo que queda del día se rechaza desde el inicio.
        config(['demo.publico_limites.adjuntar_dicom_mb_dia' => 1]);
        $this->actingAs($demo)->postJson("/studies/{$study->id}/dicom/init", ['size_bytes' => 900_000] + $payload)->assertOk();
        $this->actingAs($demo)->postJson("/studies/{$study->id}/dicom/init", ['size_bytes' => 2 * 1048576] + $payload)->assertStatus(429);
    }

    public function test_preferencias_del_visor_con_tope_de_modalidades(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        foreach (range(0, 63) as $i) {
            ViewerPreference::create(['user_id' => $medico->id, 'scope' => 'Z'.chr(65 + intdiv($i, 26)).chr(65 + $i % 26), 'learn' => true]);
        }
        $this->actingAs($medico)->putJson('/api/viewer/preferences/CT', ['learn' => true])->assertStatus(422);
        // Una que ya existe se puede seguir cambiando.
        $this->actingAs($medico)->putJson('/api/viewer/preferences/ZAA', ['learn' => false])->assertOk();
    }
}

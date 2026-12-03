<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Study;
use App\Models\StudyImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Dos huecos de la base cerrados en ExclieRAD 2.0 (datos ficticios):
 *  a) el DICOM subido a un estudio (LOCAL-{id}) y el `auth_request` del gateway (/pacs/authcheck) exigen
 *     `ver-imagenes` además de la sede: una cuenta Dependencia de la misma sede ya no pasa;
 *  b) una cuenta local desactivada con sesión abierta queda fuera en su siguiente petición.
 */
class AccesoImagenesYSesionTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private const UID = '1.2.826.0.1.3680043.10.999.1';

    private Study $study;

    private StudyImage $image;

    protected function setUp(): void
    {
        parent::setUp();
        // /pacs/authcheck solo responde a nginx, con el secreto compartido (revisión de seguridad 2.0, I8).
        config(['services.pacs.authcheck_secret' => 'secreto-authcheck-de-prueba']);
        $this->withHeader('X-Authcheck-Secret', 'secreto-authcheck-de-prueba');
        $this->study = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $this->study->forceFill(['pacs_study_uid' => self::UID])->save();
        $this->image = StudyImage::create(['study_id' => $this->study->id, 'disk' => 'local', 'status' => 'ready',
            'png_paths' => [], 'image_count' => 0, 'original_name' => 'dicom-ficticio.zip']);
    }

    private function dependencia()
    {
        $u = $this->staff(UserRole::DEPENDENCIA, $this->main);
        $u->forceFill(['payer_id' => $this->payer->id])->save();

        return $u;
    }

    public function test_dicom_subido_exige_ver_imagenes_ademas_de_la_sede(): void
    {
        $local = 'LOCAL-'.$this->image->id;

        // Dependencia de la MISMA sede: antes pasaba por la sede; ahora 403 por cada vía del DICOM subido.
        $dep = $this->dependencia();
        $this->assertFalse($dep->can('ver-imagenes'));
        $this->actingAs($dep)->getJson('/api/dicomweb/studies?StudyInstanceUID='.$local)->assertForbidden();
        $this->actingAs($dep)->getJson('/api/dicomweb/studies/'.$local.'/metadata')->assertForbidden();
        $this->actingAs($dep)->getJson('/api/dicomweb/launch/'.$this->image->id)->assertForbidden();

        // Recepción de otra sede: 403 por la sede, como antes.
        $fuera = $this->staff(UserRole::RECEPCION, $this->other);
        $this->actingAs($fuera)->getJson('/api/dicomweb/launch/'.$this->image->id)->assertForbidden();

        // Recepción de la misma sede pasa la autorización (el ZIP ficticio no existe: 404, no 403).
        $propia = $this->staff(UserRole::RECEPCION, $this->main);
        $this->actingAs($propia)->getJson('/api/dicomweb/launch/'.$this->image->id)->assertNotFound();
    }

    public function test_authcheck_del_gateway_aplica_la_regla_del_proxy_al_personal(): void
    {
        $metadata = ['X-Original-URI' => '/dicom-web/studies/'.self::UID.'/metadata'];

        // Antes: 200 a cualquier personal con sesión.
        $this->actingAs($this->dependencia())->get('/pacs/authcheck', $metadata)->assertForbidden();
        $this->actingAs($this->staff(UserRole::RECEPCION, $this->other))->get('/pacs/authcheck', $metadata)->assertForbidden();

        $propia = $this->staff(UserRole::RECEPCION, $this->main);
        $this->actingAs($propia)->get('/pacs/authcheck', $metadata)->assertOk();
        $this->actingAs($propia)->get('/pacs/authcheck', ['X-Original-URI' => '/ohif-cr/viewer?StudyInstanceUIDs='.self::UID])->assertOk();
        $this->actingAs($propia)->get('/pacs/authcheck', ['X-Original-URI' => '/ohif-cr/app.bundle.js'])->assertOk();
        // Listar el PACS: nadie.
        $this->actingAs($propia)->get('/pacs/authcheck', ['X-Original-URI' => '/dicom-web/studies'])->assertForbidden();

        // El médico ve todas las sedes.
        $medico = $this->staff(UserRole::MEDICO, $this->other);
        $this->actingAs($medico)->get('/pacs/authcheck', $metadata)->assertOk();
        $this->actingAs($medico)->get('/pacs/authcheck', ['X-Original-URI' => '/dicom-web/studies'])->assertForbidden();
    }

    public function test_cuenta_local_desactivada_con_sesion_abierta_queda_fuera(): void
    {
        $tecnico = $this->staff(UserRole::TECNICO, $this->main);
        $this->actingAs($tecnico)->get('/dashboard')->assertOk();

        // El Administrador la desactiva mientras la sesión sigue abierta.
        $tecnico->forceFill(['active' => false])->save();

        $this->actingAs($tecnico->fresh())->get('/dashboard')->assertRedirect('/');
        $this->assertGuest();
        $this->assertDatabaseHas('audit_log', ['action' => 'USER_SESSION_CLOSED_INACTIVE', 'user_id' => $tecnico->id]);

        // Una petición JSON (visor, autoguardado) recibe 401 en lugar de la redirección.
        $this->actingAs($tecnico->fresh())->getJson('/dashboard')->assertUnauthorized();
        $this->assertGuest();
        $this->assertSame(2, AuditLog::where('action', 'USER_SESSION_CLOSED_INACTIVE')->count());
    }
}

<?php

namespace Tests\Feature;

use App\Domain\Pacs\OrthancClient;
use App\Domain\Pacs\PacsEndpoint;
use App\Enums\UserRole;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\Feature\Concerns\FakesOrthanc;
use Tests\TestCase;

/**
 * Hallazgos de la base (2026-11-02): Orthanc solo por la misma máquina o por TLS, y ningún puesto lista el
 * PACS por el proxy (QIDO sin StudyInstanceUID = 403 también para quien ve todas las sedes).
 */
class PacsEndpointGuardTest extends TestCase
{
    use BuildsPortalFixtures;
    use FakesOrthanc;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Setting::flushCache();
        $this->setUpPortalFixtures();
        $this->setUpOrthanc();
    }

    public function test_solo_loopback_o_tls(): void
    {
        foreach (['http://127.0.0.1:8042', 'http://localhost:9181', 'http://[::1]:8042', 'http://127.0.0.2:8042', 'https://pacs.ejemplo.test', 'https://10.0.0.5:8043'] as $ok) {
            $this->assertTrue(PacsEndpoint::allows($ok), $ok);
        }
        foreach (['http://10.0.0.5:8042', 'http://203.0.113.15:8042', 'http://pacs.ejemplo.test:8042', 'ftp://127.0.0.1', '127.0.0.1:8042', '', 'http://'] as $bad) {
            $this->assertFalse(PacsEndpoint::allows($bad), $bad);
        }
    }

    public function test_http_plano_a_otra_maquina_apaga_el_pacs_sin_llamarlo(): void
    {
        config(['services.pacs.base_url' => 'http://203.0.113.15:8042']);
        Log::spy();
        $admin = $this->staff(UserRole::ADMIN);
        $patient = $this->patient();
        $this->study($patient, ['pacs_study_uid' => '1.2.3.9']);

        $this->assertFalse(PacsEndpoint::configured());
        $this->assertFalse(app(OrthancClient::class)->configured());

        $this->actingAs($admin)->getJson('/api/dicomweb/studies?StudyInstanceUID=1.2.3.9')
            ->assertOk()->assertExactJson([]);
        Http::assertNothingSent();
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg) => str_contains($msg, 'PACS apagado'))->atLeast()->once();
    }

    public function test_ningun_puesto_lista_el_pacs_ni_quien_ve_todas_las_sedes(): void
    {
        foreach ([UserRole::ADMIN, UserRole::MEDICO] as $role) {
            $user = $this->staff($role);
            $this->actingAs($user)->getJson('/api/dicomweb/studies')->assertForbidden();
            $this->actingAs($user)->getJson('/api/dicomweb/studies?PatientName=*')->assertForbidden();
        }
        Http::assertNotSent(fn ($r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/dicom-web/studies'));

        // Con un estudio concreto sí pasa (el visor siempre abre uno).
        $admin = $this->staff(UserRole::ADMIN);
        $this->study($this->patient(), ['pacs_study_uid' => '1.2.3.10']);
        $this->actingAs($admin)->getJson('/api/dicomweb/studies?StudyInstanceUID=1.2.3.10')->assertOk();
    }
}

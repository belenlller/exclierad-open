<?php

namespace Tests\Feature;

use App\Models\ConsentForm;
use App\Support\Brand;
use App\Support\PrivacyNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Aviso de privacidad en el portal de pacientes (LFPDPPP, DOF 20-mar-2025, art. 16 fracción II): las
 * pantallas que recaban o muestran datos por medio electrónico llevan el aviso simplificado y el sitio
 * del integral. El texto sale de la marca (nunca escrito a mano en Vue) y el consentimiento de Exclie
 * existe solo como texto versionado con enlace a su sección del aviso.
 */
class PrivacyNoticeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config([
            'brand.legal_name' => 'Gabinete Ficticio, S.A. de C.V.',
            'brand.address' => 'Calle Inventada 1, Col. Prueba, C.P. 00000, Ciudad Ficticia',
            'brand.contact_phone' => '(000) 000 0000',
            'brand.privacy_url' => 'https://clinica-ficticia.test/aviso-de-privacidad/',
            'brand.privacy_short_url' => '',
        ]);
    }

    public function test_el_resumen_lleva_responsable_domicilio_datos_sensibles_finalidades_y_arco(): void
    {
        $brand = Brand::all();

        foreach ([
            'Gabinete Ficticio, S.A. de C.V.', 'Calle Inventada 1', 'datos de salud, que son sensibles',
            'NOM-004', 'NOM-024', 'limitar la divulgación', 'derechos ARCO', '(000) 000 0000',
        ] as $text) {
            $this->assertStringContainsString($text, $brand['privacy_summary']);
        }
        // Sin aviso simplificado propio, el portal enlaza al integral; la sección de Exclie es su ancla.
        $this->assertSame('https://clinica-ficticia.test/aviso-de-privacidad/', $brand['privacy_short_url']);
        $this->assertSame('https://clinica-ficticia.test/aviso-de-privacidad/#exclie', $brand['privacy_transfer_url']);
    }

    public function test_el_aviso_simplificado_tiene_su_propia_url_cuando_se_configura(): void
    {
        config(['brand.privacy_short_url' => 'https://clinica-ficticia.test/aviso-de-privacidad/simplificado/']);

        $this->assertSame('https://clinica-ficticia.test/aviso-de-privacidad/simplificado/', Brand::all()['privacy_short_url']);
    }

    public function test_sin_aviso_configurado_no_se_inventan_enlaces(): void
    {
        config(['brand.privacy_url' => '', 'brand.privacy_short_url' => '']);
        $brand = Brand::all();

        $this->assertSame('', $brand['privacy_url']);
        $this->assertSame('', $brand['privacy_short_url']);
        $this->assertSame('', $brand['privacy_transfer_url']);
        $this->assertStringContainsString('Gabinete Ficticio', $brand['privacy_summary']);
    }

    public function test_el_portal_publico_recibe_el_aviso_en_la_prop_brand(): void
    {
        $this->get('/resultados')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ResultPortal')
                ->where('brand.privacy_url', 'https://clinica-ficticia.test/aviso-de-privacidad/')
                ->where('brand.privacy_short_url', 'https://clinica-ficticia.test/aviso-de-privacidad/')
                ->where('brand.privacy_summary', fn ($v) => str_contains((string) $v, 'datos de salud, que son sensibles')));
    }

    public function test_el_login_de_la_cuenta_de_paciente_tambien_lo_recibe(): void
    {
        $this->get('/portal/login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('PortalLogin')
                ->where('brand.privacy_url', 'https://clinica-ficticia.test/aviso-de-privacidad/'));
    }

    public function test_el_texto_de_consentimiento_de_exclie_esta_versionado_y_dice_lo_esencial(): void
    {
        $text = PrivacyNotice::exclieConsentText('Gabinete Ficticio, S.A. de C.V.');

        foreach ([
            'Gabinete Ficticio, S.A. de C.V.', 'Exclie, S.A. de C.V.', 'Bóveda del Paciente',
            'no se copian a Exclie', 'Estados Unidos', 'revocar', 'voluntaria',
            'Versión '.PrivacyNotice::EXCLIE_CONSENT_VERSION,
        ] as $needle) {
            $this->assertStringContainsString($needle, $text);
        }
        $this->assertSame(hash('sha256', $text), PrivacyNotice::exclieConsentHash('Gabinete Ficticio, S.A. de C.V.'));
        $this->assertArrayHasKey(PrivacyNotice::EXCLIE_CONSENT_TYPE, ConsentForm::TYPES);
    }

    public function test_las_pantallas_del_portal_montan_el_aviso_y_no_escriben_el_texto_a_mano(): void
    {
        $pages = ['ResultPortal', 'ResultPortalVerify', 'ResultPortalLocked', 'ResultPortalDashboard', 'PortalLogin', 'PortalClaim', 'PortalHome'];
        foreach ($pages as $page) {
            $vue = file_get_contents(resource_path("js/Pages/{$page}.vue"));
            $this->assertStringContainsString('<PortalPrivacyNotice', $vue, "{$page} muestra el aviso simplificado");
            $this->assertStringNotContainsString('S.A. de C.V.', $vue, "{$page} no escribe la razón social a mano");
        }
        $component = file_get_contents(resource_path('js/Components/PortalPrivacyNotice.vue'));
        $this->assertStringContainsString('brand.privacy_summary', $component);
        $this->assertStringContainsString('brand.privacy_url', $component);
    }
}

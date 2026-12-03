<?php

namespace Tests\Feature;

use App\Support\Brand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Hallazgo M-2 del beta: el login de la instancia de hemodiálisis (hemodiálisis) hablaba de «centro de imagen» y de
 * «worklist DICOM». El panel de bienvenida sale de la marca: BRAND_LOGIN_* o el texto del giro de la
 * instancia (FEATURE_HEMODIALISIS).
 */
class BrandLoginPanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['brand.login_headline' => '', 'brand.login_intro' => '', 'brand.login_features' => '']);
    }

    public function test_instancia_de_imagen_usa_el_texto_de_imagen(): void
    {
        config(['features.hemodialisis' => false]);

        $this->get('/login')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('brand.login_headline', 'La plataforma clínica para tu centro de imagen.')
            ->where('brand.login_features', fn ($f) => in_array('Worklist DICOM y visor de imágenes', collect($f)->all(), true)));
    }

    public function test_instancia_de_hemodialisis_no_habla_de_imagen(): void
    {
        config(['features.hemodialisis' => true, 'brand.product' => 'Centro Renal Demo', 'brand.clinic_name' => 'Centro Renal Demo',
            'brand.tagline' => 'Centro de Hemodiálisis']);

        $brand = Brand::all();
        $this->assertStringContainsString('hemodiálisis', $brand['login_headline']);
        $texto = $brand['login_headline'].' '.$brand['login_intro'].' '.implode(' ', $brand['login_features']);
        foreach (['imagen', 'DICOM', 'Worklist', 'Interpretación'] as $ajeno) {
            $this->assertStringNotContainsStringIgnoringCase($ajeno, $texto, "El login de hemodiálisis no debe decir «{$ajeno}».");
        }
        // Nombre y lema distintos: el panel no repite «Centro Renal Demo / Centro Renal Demo».
        $this->assertSame('Centro de Hemodiálisis', $brand['tagline']);
    }

    public function test_las_variables_brand_login_mandan_campo_por_campo(): void
    {
        config([
            'features.hemodialisis' => true,
            'brand.login_headline' => 'Bienvenido a la unidad.',
            'brand.login_features' => ' Uno | | Dos ',
        ]);

        $brand = Brand::all();
        $this->assertSame('Bienvenido a la unidad.', $brand['login_headline']);
        $this->assertSame(['Uno', 'Dos'], $brand['login_features']);
        // El que no se configuró cae al texto del giro.
        $this->assertStringContainsString('hemodiálisis', $brand['login_intro']);
    }

    public function test_el_panel_del_login_no_trae_texto_fijo_de_radiologia(): void
    {
        $vue = file_get_contents(resource_path('js/Components/AuthBrandPanel.vue'));

        $this->assertStringContainsString('brand.login_headline', $vue);
        $this->assertStringNotContainsString('centro de imagen', $vue);
        $this->assertStringNotContainsString('Worklist DICOM', $vue);
    }
}

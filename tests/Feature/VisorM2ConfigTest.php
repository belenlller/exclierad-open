<?php

namespace Tests\Feature;

use Tests\Support\ClientTraces;
use Tests\TestCase;

/**
 * Segunda matriz, visor: la extensión nueva se carga después de visor-exclie.js (usa sus utilidades) y antes de
 * OHIF (registra su modo y su extensión en window.config), y visor-exclie.js publica esas utilidades en un solo
 * bloque al final.
 */
class VisorM2ConfigTest extends TestCase
{
    public function test_la_extension_de_la_segunda_matriz_se_carga_en_orden(): void
    {
        $index = (string) file_get_contents(public_path('ohif/index.html'));
        $base = strpos($index, '/ohif/exclie/visor-exclie.js?v=');
        $calc = strpos($index, '/ohif/exclie/m2-calculos.js?v=');
        $m2 = strpos($index, '/ohif/exclie/visor-m2.js?v=');
        $bundle = strpos($index, '/ohif/app.bundle.');

        $this->assertNotFalse($calc);
        $this->assertNotFalse($m2);
        $this->assertTrue($base < $calc && $calc < $m2 && $m2 < $bundle);
        $this->assertFileExists(public_path('ohif/exclie/m2-calculos.js'));
        $this->assertFileExists(public_path('ohif/exclie/visor-m2.js'));
    }

    public function test_visor_exclie_publica_sus_utilidades_en_un_solo_bloque(): void
    {
        $js = (string) file_get_contents(public_path('ohif/exclie/visor-exclie.js'));
        $this->assertSame(1, substr_count($js, 'S.lib = {'));
        foreach (['panelComponent', 'PANEL_RENDERERS', 'jumpToImage', 'savePresentationState', 'priorRule'] as $name) {
            $this->assertMatchesRegularExpression('/S\.lib = \{[^}]*\b'.$name.'\b/s', $js, $name);
        }
        $m2 = (string) file_get_contents(public_path('ohif/exclie/visor-m2.js'));
        // Sin nombres de clínica ni de cliente escritos a mano.
        $this->assertSame([], ClientTraces::find($m2));
    }
}

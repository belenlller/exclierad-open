<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Configuración del OHIF publicado (C-7 de la prueba de carga): cada frame del visor ocupa un proceso de
 * PHP-FPM (24 en total), así que el visor pide pocas cosas a la vez en lugar de las ~100 que permite
 * por omisión con HTTP/2.
 */
class OhifConfigTest extends TestCase
{
    public function test_el_visor_limita_las_peticiones_simultaneas(): void
    {
        $config = (string) file_get_contents(public_path('ohif/app-config.js'));

        $this->assertStringContainsString('maxNumRequests:{interaction:8,thumbnail:4,prefetch:4}', $config);
        $this->assertSame(1, substr_count($config, 'maxNumRequests'));
    }

    public function test_el_index_pide_la_configuracion_con_una_version_nueva(): void
    {
        $index = (string) file_get_contents(public_path('ohif/index.html'));

        // Cambia con cada ajuste del app-config para que el navegador no use la copia vieja.
        $this->assertMatchesRegularExpression('#/ohif/app-config\.js\?v=20261119a"#', $index);
    }

    public function test_la_extension_propia_del_visor_se_carga_despues_de_la_configuracion(): void
    {
        $index = (string) file_get_contents(public_path('ohif/index.html'));
        $config = strpos($index, '/ohif/app-config.js');
        $extension = strpos($index, '/ohif/exclie/visor-exclie.js?v=');
        $bundle = strpos($index, '/ohif/app.bundle.');

        // La extensión agrega su modo y su extensión a window.config: tiene que ir entre la configuración y OHIF.
        $this->assertNotFalse($extension);
        $this->assertTrue($config < $extension && $extension < $bundle);
        $this->assertFileExists(public_path('ohif/exclie/visor-exclie.js'));
        // La configuración ya no trae atajos ni presets que ningún comando leía (los pone la extensión).
        $cfg = (string) file_get_contents(public_path('ohif/app-config.js'));
        $this->assertStringNotContainsString('windowLevelPreset1', $cfg);
        $this->assertStringContainsString('window.__exclieReact=React', $cfg);
    }
}

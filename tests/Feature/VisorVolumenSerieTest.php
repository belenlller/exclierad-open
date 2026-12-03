<?php

namespace Tests\Feature;

use App\Support\Brand;
use Tests\TestCase;

/**
 * Visor: los visores de volumen (MPR, 3D, PET-CT) se arman sobre una serie de imagen volumétrica. En el demo, la TC de
 * tórax que abre con dos estudios en la URL (la TC y su estudio de objetos de lectura) dejaba los tres planos del MPR
 * negros («No actor found for the given volumeId: undefined») porque el MPR se armaba sobre una segmentación. El
 * recorrido en navegador está en la nota de diseño interna; aquí se cuida que el arreglo no se pierda en los scripts.
 */
class VisorVolumenSerieTest extends TestCase
{
    public function test_los_protocolos_propios_solo_eligen_series_de_imagen(): void
    {
        $js = (string) file_get_contents(public_path('ohif/exclie/visor-exclie.js'));
        $this->assertStringContainsString("attribute: 'exclieImagen', required: true", $js);
        $this->assertStringContainsString("addCustomAttribute('exclieImagen'", $js);
        foreach (['SEG', 'SR', 'PR', 'DOC', 'RTSTRUCT'] as $mod) {
            $this->assertMatchesRegularExpression("/NOT_IMAGE_MODALITIES = \\[[^\\]]*'{$mod}'/", $js);
        }
        // Las de TC prefieren series de corte sobre el topograma.
        $this->assertSame(4, substr_count($js, 'ctSeries()'));
    }

    public function test_la_disposicion_recordada_y_el_cambio_de_protocolo_cuidan_la_serie_de_volumen(): void
    {
        $m2 = (string) file_get_contents(public_path('ohif/exclie/visor-m2.js'));
        $this->assertStringContainsString('if (isVolumeProtocol(proto) && !(await ensureActiveVolume()))', $m2);
        $this->assertStringContainsString('EVENTS.PROTOCOL_CHANGED, later(fixVolumeViewports', $m2);
        $this->assertStringContainsString('retryLayoutPrefWhenVolumeArrives()', $m2);
        // Aviso «Cargando volumen: N %» y pintado de los visores al completarse cada volumen (no mueve la cámara).
        $this->assertStringContainsString("'Cargando volumen: ' + p.pct + ' %'", $m2);
        $this->assertStringContainsString('Events.IMAGE_VOLUME_LOADING_COMPLETED', $m2);
        $this->assertStringContainsString('re.renderViewports(ids)', $m2);
        // PET invertido con fondo blanco, coherente con el volumen.
        $this->assertMatchesRegularExpression("/viewportId: 'exclie-pt'[^}]*background: \\[1, 1, 1\\]/", $m2);
        // Los scripts nuevos llegan con versión nueva (el navegador no se queda con la anterior).
        $html = (string) file_get_contents(public_path('ohif/index.html'));
        $this->assertStringContainsString('visor-exclie.js?v=20261123m001', $html);
        $this->assertStringContainsString('visor-m2.js?v=20261119m2g', $html);
    }

    public function test_la_pantalla_de_acceso_no_lleva_rayas_largas(): void
    {
        $this->assertStringNotContainsString('—', (string) (Brand::shared()['intro'] ?? json_encode(Brand::shared())));
        $this->assertStringNotContainsString('—', json_encode(Brand::shared(), JSON_UNESCAPED_UNICODE));
    }
}

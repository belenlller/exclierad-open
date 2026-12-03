<?php

namespace Tests\Unit;

use App\Domain\Illustration\Services\IllustrationImaging;
use PHPUnit\Framework\TestCase;

/**
 * Geometría de la ilustración: el recorte nunca se sale de la imagen, la deriva distingue «conservó el
 * tejido» de «lo redibujó», y la recomposición no toca un solo píxel fuera del círculo.
 */
class IllustrationImagingTest extends TestCase
{
    private IllustrationImaging $im;

    protected function setUp(): void
    {
        parent::setUp();
        $this->im = new IllustrationImaging;
    }

    private function textured(int $w, int $h): \GdImage
    {
        $img = imagecreatetruecolor($w, $h);
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $v = max(0, min(255, (int) (110 + 60 * sin($x / 7.0) * cos($y / 11.0))));
                imagesetpixel($img, $x, $y, ($v << 16) | ($v << 8) | $v);
            }
        }

        return $img;
    }

    public function test_el_recorte_se_corre_para_no_salirse_de_la_imagen(): void
    {
        // Zona en la esquina: el cuadrado se pega al borde y el círculo queda descentrado dentro.
        $g = $this->im->geometry(600, 800, ['cx' => 0.0, 'cy' => 1.0, 'radius' => 0.1], 2.0, 192);
        $this->assertSame(0, $g['x']);
        $this->assertSame(800 - $g['side'], $g['y']);
        $this->assertSame(240, $g['side']); // 2 × 2 × (0.1 × 600)
        $this->assertEqualsWithDelta(0.0, $g['ccx'], 0.01);
        $this->assertEqualsWithDelta($g['side'], $g['ccy'], 0.01);

        // Zona diminuta: el recorte respeta el mínimo de píxeles.
        $this->assertSame(192, $this->im->geometry(600, 800, ['cx' => 0.5, 'cy' => 0.5, 'radius' => 0.02], 2.0, 192)['side']);

        // Radio fuera de rango: se acota (0.25 del lado menor) y el recorte no pasa del lado menor.
        $g = $this->im->geometry(600, 800, ['cx' => 0.5, 'cy' => 0.5, 'radius' => 0.9], 2.0, 192);
        $this->assertSame(150.0, $g['r']);
        $this->assertLessThanOrEqual(600, $g['side']);
        $this->assertGreaterThanOrEqual(0, $g['x']);
        $this->assertLessThanOrEqual(600, $g['x'] + $g['side']);
    }

    public function test_la_deriva_es_cero_si_el_anillo_no_cambia_y_alta_si_cambia(): void
    {
        $g = $this->im->geometry(400, 400, ['cx' => 0.5, 'cy' => 0.5, 'radius' => 0.1], 2.0, 64);
        $crop = $this->im->crop($this->textured(400, 400), $g);

        // Cambio solo DENTRO del círculo.
        $inside = imagecreatetruecolor($g['side'], $g['side']);
        imagecopy($inside, $crop, 0, 0, 0, 0, $g['side'], $g['side']);
        imagefilledellipse($inside, (int) $g['ccx'], (int) $g['ccy'], (int) $g['r'], (int) $g['r'], 0xFFFFFF);
        $this->assertLessThan(0.01, $this->im->drift($crop, $inside, $g));

        // Todo cambiado (negativo): deriva alta.
        $neg = imagecreatetruecolor($g['side'], $g['side']);
        imagecopy($neg, $crop, 0, 0, 0, 0, $g['side'], $g['side']);
        imagefilter($neg, IMG_FILTER_NEGATE);
        $this->assertGreaterThan(0.1, $this->im->drift($crop, $neg, $g));
    }

    /** Vista «de demo»: fondo plano en 30 (no 0, como la del PACS con VOI LUT sigmoide) y mama a la izquierda. */
    private function demoLike(int $bg): \GdImage
    {
        $w = 400;
        $h = 480;
        $img = imagecreatetruecolor($w, $h);
        imagefilledrectangle($img, 0, 0, $w, $h, ($bg << 16) | ($bg << 8) | $bg);
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if ((($x / 180) ** 2 + (($y - 240) / 220) ** 2) < 1) {
                    $v = max(0, min(255, (int) (110 + 50 * sin($x / 7.0) * cos($y / 9.0))));
                    imagesetpixel($img, $x, $y, ($v << 16) | ($v << 8) | $v);
                }
            }
        }

        return $img;
    }

    public function test_el_mapa_de_tejido_halla_el_fondo_aunque_no_sea_negro(): void
    {
        foreach ([0, 30] as $bg) {
            $map = $this->im->tissueMap($this->demoLike($bg));
            $this->assertTrue($map['has_background'], "Fondo plano en {$bg}.");
            $this->assertEqualsWithDelta($bg, $map['background'], 2);
            $this->assertLessThanOrEqual(160, max($map['w'], $map['h']));

            // Centro de la imagen: fondo (ahí caía el círculo por omisión). Sobre la mama: tejido.
            $this->assertLessThan(0.05, $this->im->tissueFraction($map, ['cx' => 0.75, 'cy' => 0.5, 'radius' => 0.08]));
            $this->assertGreaterThan(0.9, $this->im->tissueFraction($map, ['cx' => 0.2, 'cy' => 0.5, 'radius' => 0.08]));
            // Mitad y mitad en el borde de la mama: ni bloqueada ni «toda tejido».
            $mitad = $this->im->tissueFraction($map, ['cx' => 0.45, 'cy' => 0.5, 'radius' => 0.1]);
            $this->assertGreaterThan(0.2, $mitad);
            $this->assertLessThan(0.8, $mitad);
        }
    }

    public function test_sin_fondo_plano_no_se_juzga_la_zona(): void
    {
        // Todo tejido (textura sin fondo): no hay con qué comparar; no se bloquea nada.
        $map = $this->im->tissueMap($this->textured(300, 300));
        $this->assertFalse($map['has_background']);
        $this->assertNull($this->im->tissueFraction($map, ['cx' => 0.5, 'cy' => 0.5, 'radius' => 0.1]));
    }

    public function test_la_recomposicion_no_toca_nada_fuera_del_circulo(): void
    {
        $work = $this->textured(300, 300);
        $g = $this->im->geometry(300, 300, ['cx' => 0.5, 'cy' => 0.5, 'radius' => 0.1], 2.0, 64);
        $white = imagecreatetruecolor($g['side'], $g['side']);
        imagefilledrectangle($white, 0, 0, $g['side'], $g['side'], 0xFFFFFF);

        $out = $this->im->recompose($work, $white, $g);
        $cx = $g['x'] + $g['ccx'];
        $cy = $g['y'] + $g['ccy'];
        $fuera = 0;
        $cambiados = 0;
        for ($y = 0; $y < 300; $y++) {
            for ($x = 0; $x < 300; $x++) {
                if (hypot($x - $cx, $y - $cy) >= $g['r']) {
                    $fuera++;
                    $cambiados += imagecolorat($out, $x, $y) !== imagecolorat($work, $x, $y) ? 1 : 0;
                }
            }
        }
        $this->assertGreaterThan(0, $fuera);
        $this->assertSame(0, $cambiados, 'Fuera del círculo los píxeles son los originales.');
        // Y en el centro sí entró el generado.
        $this->assertSame(0xFFFFFF, imagecolorat($out, (int) $cx, (int) $cy));
    }
}

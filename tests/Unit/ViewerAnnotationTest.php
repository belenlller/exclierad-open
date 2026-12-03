<?php

namespace Tests\Unit;

use App\Domain\Pacs\Viewer\AnnotationGeometry;
use App\Domain\Pacs\Viewer\AnnotationStyle;
use App\Domain\Pacs\Viewer\CieLab;
use App\Domain\Pacs\Viewer\DicomUid;
use App\Domain\Pacs\Viewer\PresentationStateWriter;
use PHPUnit\Framework\TestCase;

/** Conversión de anotaciones del visor a objetos GSPS y de regreso, colores CIELab y UID. Sin DCMTK. */
class ViewerAnnotationTest extends TestCase
{
    public function test_color_cielab_ida_y_vuelta(): void
    {
        foreach (['#ff3030', '#30c0ff', '#ffff00', '#00ff00', '#ffffff', '#000000', '#7f7f7f'] as $hex) {
            $back = CieLab::toHex(CieLab::fromHex($hex));
            foreach ([1, 3, 5] as $i) {
                $this->assertEqualsWithDelta(hexdec(substr($hex, $i, 2)), hexdec(substr($back, $i, 2)), 2, "{$hex} -> {$back}");
            }
        }
        // Blanco: L* = 100, a* = b* = 0 (32896 es el cero en la escala de DICOM).
        [$l, $a, $b] = CieLab::fromHex('#ffffff');
        $this->assertSame(65535, $l);
        $this->assertEqualsWithDelta(32896, $a, 200);
        $this->assertEqualsWithDelta(32896, $b, 200);
    }

    public function test_cada_herramienta_va_al_tipo_grafico_estandar_y_regresa(): void
    {
        $style = AnnotationStyle::from([]);
        $cases = [
            ['EllipticalROI', [[50, 70], [50, 30], [40, 50], [60, 50]], 'ELLIPSE'],
            ['CircleROI', [[50, 50], [60, 50]], 'CIRCLE'],
            ['RectangleROI', [[10, 10], [30, 10], [10, 20], [30, 20]], 'POLYLINE'],
            ['Length', [[1, 1], [9, 9]], 'POLYLINE'],
            ['Angle', [[1, 1], [5, 5], [9, 1]], 'POLYLINE'],
            ['Probe', [[4, 4]], 'POINT'],
        ];
        foreach ($cases as [$tool, $points, $type]) {
            [$graphics] = AnnotationGeometry::toDicom(['tool' => $tool, 'points' => $points], $style);
            $this->assertSame($type, $graphics[0]['type'], $tool);
            // Sin grupo gráfico (GSPS de otro equipo) se reconoce por la forma.
            $back = AnnotationGeometry::toViewer(null, $graphics, []);
            $this->assertSame($tool, $back['tool'], $tool);
            $this->assertEquals($points, $back['points'], $tool);
        }
    }

    public function test_flecha_con_texto_es_un_objeto_de_texto_con_ancla(): void
    {
        [$graphics, $texts] = AnnotationGeometry::toDicom(['tool' => 'ArrowAnnotate', 'points' => [[10, 10], [40, 30]], 'text' => 'Quiste'], AnnotationStyle::from(['fontSize' => 20]));
        $this->assertSame([], $graphics);
        $this->assertSame([10.0, 10.0], $texts[0]['anchor']);
        $this->assertSame([40.0, 30.0], $texts[0]['box'][0]);
        $back = AnnotationGeometry::toViewer('ArrowAnnotate', [], $texts);
        $this->assertSame(['tool' => 'ArrowAnnotate', 'points' => [[10.0, 10.0], [40.0, 30.0]], 'text' => 'Quiste'], $back);
    }

    public function test_estilo_legible_en_la_descripcion_del_grupo(): void
    {
        $s = AnnotationStyle::from(['color' => '#FF3030', 'lineWidth' => 3, 'fontSize' => 22, 'fontFamily' => 'Menlo, Consolas, monospace', 'textOnly' => true]);
        $this->assertSame('color=#ff3030; grosor=3; letra=22; tipo=mono; solo-texto=si', $s->describe());
        $this->assertEquals($s, AnnotationStyle::parse($s->describe()));
        $this->assertSame('monospace', $s->cssFontName());
    }

    public function test_etiqueta_cs_y_uid_validos(): void
    {
        $this->assertSame('NODULO PULMON', PresentationStateWriter::contentLabel('Nódulo pulmón'));
        $this->assertSame('ANOTACIONES', PresentationStateWriter::contentLabel('¿?'));
        $this->assertSame(16, strlen(PresentationStateWriter::contentLabel(str_repeat('a', 40))));
        $uid = DicomUid::make();
        $this->assertMatchesRegularExpression('/^2\.25\.[1-9][0-9]{0,38}$/', $uid);
        $this->assertLessThanOrEqual(64, strlen($uid));
    }
}

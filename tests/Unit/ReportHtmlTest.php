<?php

namespace Tests\Unit;

use App\Support\ReportHtml;
use PHPUnit\Framework\TestCase;

/**
 * Reportes con marcado HTML (por ejemplo, de CKEditor): lista blanca al mostrar y al imprimir.
 * Se conserva el formato clínico (negritas, listas, párrafos, tablas simples) y se descarta todo
 * lo que pueda ejecutar código, cargar recursos o romper el impreso.
 */
class ReportHtmlTest extends TestCase
{
    public function test_conserva_el_formato_de_ckeditor(): void
    {
        $html = '<p><strong>T&Eacute;CNICA:</strong> Se realiz&oacute; estudio.</p>'
            .'<ul><li>H&iacute;gado <b>normal</b></li><li>Bazo <i>sin</i> lesiones</li></ul>'
            .'<ol start="3"><li>uno</li></ol>'
            .'<table border="1" style="width:500px"><tbody><tr><td colspan="2">Medida</td></tr><tr><th>Riñón</th><td>10 cm</td></tr></tbody></table>';

        $this->assertSame(
            '<p><strong>TÉCNICA:</strong> Se realizó estudio.</p>'
            .'<ul><li>Hígado <strong>normal</strong></li><li>Bazo <em>sin</em> lesiones</li></ul>'
            .'<ol start="3"><li>uno</li></ol>'
            .'<table><tbody><tr><td colspan="2">Medida</td></tr><tr><th>Riñón</th><td>10 cm</td></tr></tbody></table>',
            ReportHtml::sanitize($html),
        );
    }

    public function test_descarta_scripts_estilos_iframes_y_atributos_peligrosos(): void
    {
        $html = '<p onclick="alert(1)" style="color:red;text-align:center;background:url(http://x)">Centro</p>'
            .'<script>alert(1)</script><style>p{display:none}</style>'
            .'<iframe src="https://evil.test"></iframe><object data="x"></object><embed src="x">'
            .'<img src="http://169.254.169.254/" onerror="alert(1)">'
            .'<a href="javascript:alert(1)">enlace</a>'
            .'<svg onload="alert(1)"><script>alert(2)</script></svg>'
            .'<form action="/x"><input name="a"><button>Enviar</button></form>'
            .'<!-- comentario --><p>fin</p>';

        $clean = ReportHtml::sanitize($html);

        $this->assertSame('<p style="text-align:center">Centro</p>enlace<p>fin</p>', $clean);
        foreach (['<script', 'alert', 'onclick', 'onerror', 'onload', '<iframe', '<img', 'javascript:', 'url(', '<style', '<form', '<input'] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, $clean);
        }
    }

    public function test_lo_pegado_de_word_se_limpia_y_conserva_negritas_por_estilo(): void
    {
        $html = '<p class="MsoNormal"><span style="font-weight:bold">Conclusi&oacute;n</span>'
            .'<font face="Arial"><span style="font-style:italic;text-decoration:underline">quiste</span></font><o:p></o:p></p>';

        $this->assertSame('<p><strong>Conclusión</strong><em><u>quiste</u></em></p>', ReportHtml::sanitize($html));
    }

    public function test_texto_escapado_no_se_vuelve_marcado(): void
    {
        $clean = ReportHtml::sanitize('<p>Se lee &lt;script&gt;alert(1)&lt;/script&gt; textual</p>');

        $this->assertSame('<p>Se lee &lt;script&gt;alert(1)&lt;/script&gt; textual</p>', $clean);
    }

    public function test_el_anidamiento_excesivo_se_aplana_a_texto(): void
    {
        $html = str_repeat('<div>', 60).'hondo'.str_repeat('</div>', 60);

        $clean = ReportHtml::sanitize($html);

        $this->assertStringContainsString('hondo', $clean);
        $this->assertLessThanOrEqual(40, substr_count($clean, '<div>'));
    }

    public function test_texto_llano_se_escapa_y_respeta_saltos(): void
    {
        $this->assertFalse(ReportHtml::isHtml("Lesión < 5 mm\nsin cambios"));
        $this->assertSame("Lesión &lt; 5 mm<br>\nsin cambios", ReportHtml::render("Lesión < 5 mm\nsin cambios"));
        $this->assertTrue(ReportHtml::isHtml('<p>Hola</p>'));
        $this->assertTrue(ReportHtml::isHtml('Hola&nbsp;mundo'));
    }

    public function test_texto_llano_para_el_editor(): void
    {
        $html = '<p><strong>HALLAZGOS:</strong></p><ul><li>H&iacute;gado normal</li><li>Bazo normal</li></ul>'
            .'<ol start="2"><li>Uno</li><li>Dos</li></ol><p>&nbsp;</p>'
            .'<table><tr><td>Riñón</td><td>10 cm</td></tr></table><p>Fin<br>de reporte</p><script>x()</script>';

        $this->assertSame(
            "HALLAZGOS:\n\n• Hígado normal\n• Bazo normal\n\n2. Uno\n3. Dos\n\nRiñón | 10 cm\n\nFin\nde reporte",
            ReportHtml::toPlainText($html),
        );
    }
}

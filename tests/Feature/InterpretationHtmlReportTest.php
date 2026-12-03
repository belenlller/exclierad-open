<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Interpretation;
use App\Services\InterpretationPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * P1: un reporte guardado con marcado HTML (de un editor enriquecido o de otro sistema) debe verse
 * bien en pantalla y en el PDF sin abrir la puerta a código ajeno, y sigue la NOM-004: un reporte
 * aprobado no se edita en sitio ni se vuelve a aprobar; corregirlo es una versión nueva.
 */
class InterpretationHtmlReportTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    private const REPORTE_HTML = '<p><strong>T&Eacute;CNICA:</strong> Cortes axiales.</p>'
        .'<p><strong>HALLAZGOS:</strong></p><ul><li>H&iacute;gado normal.</li><li>Bazo normal.</li></ul>'
        .'<table border="1"><tr><td>Riñón derecho</td><td>10.2 cm</td></tr></table>'
        .'<script>alert(1)</script><img src="http://169.254.169.254/" onerror="alert(1)">'
        .'<p style="color:red" onclick="x()">CONCLUSI&Oacute;N: estudio normal.</p>';

    public function test_en_pantalla_viaja_saneado_y_en_texto_llano_nunca_crudo(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $service = $this->service('Abdomen superior');
        $study = $this->study([$service], $medico);
        $this->htmlReport($study, $service, self::REPORTE_HTML, $medico);

        $this->actingAs($medico)->get(route('interpretations.legacy'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('studies.0.interpretations.0.text')
                ->where('studies.0.interpretations.0.text_html', fn ($html) => str_contains($html, '<strong>TÉCNICA:</strong>')
                    && str_contains($html, '<li>Hígado normal.</li>')
                    && str_contains($html, '<td>Riñón derecho</td>')
                    && ! str_contains($html, 'script') && ! str_contains($html, 'onerror')
                    && ! str_contains($html, '<img') && ! str_contains($html, 'onclick'))
                ->where('studies.0.interpretations.0.text_plain', fn ($text) => str_contains($text, "• Hígado normal.\n• Bazo normal.")
                    && str_contains($text, 'Riñón derecho | 10.2 cm')
                    && ! str_contains($text, '<')));
    }

    public function test_el_texto_llano_del_sistema_nuevo_no_cambia(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $service = $this->service('Tórax simple');
        $study = $this->study([$service], $medico);
        $this->saveReport($medico, $study, $service, "Lesión < 5 mm.\nSin cambios.");

        $this->actingAs($medico)->get(route('interpretations.legacy'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('studies.0.interpretations.0.text', "Lesión < 5 mm.\nSin cambios.")
                ->where('studies.0.interpretations.0.text_html', null));
    }

    public function test_el_pdf_imprime_el_html_saneado(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $service = $this->service('Abdomen superior');
        $study = $this->study([$service], $medico);
        $report = $this->htmlReport($study, $service, self::REPORTE_HTML, $medico);

        $html = app(InterpretationPdfService::class)->html($study, collect([$report]));

        $this->assertStringContainsString('<p><strong>TÉCNICA:</strong> Cortes axiales.</p>', $html);
        $this->assertStringContainsString('<ul><li>Hígado normal.</li><li>Bazo normal.</li></ul>', $html);
        $this->assertStringContainsString('<p>CONCLUSIÓN: estudio normal.</p>', $html);
        foreach (['alert(1)', 'onerror', '169.254.169.254', 'onclick', 'color:red'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $html);
        }
        // El reporte en HTML trae sus propias secciones: sin la etiqueta «Hallazgos» encima.
        $this->assertStringNotContainsString('>Hallazgos</span>', $html);
        $this->assertStringNotContainsString('BORRADOR', $html, 'Aprobado: sin marca de borrador.');

        $this->actingAs($medico)->get(route('interpretations.pdf', $report->id))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_el_texto_llano_en_el_pdf_se_escapa(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $service = $this->service('Tórax simple');
        $study = $this->study([$service], $medico);
        $this->saveReport($medico, $study, $service, "Nódulo < 5 mm & quiste >3 cm\nsegunda línea");

        $html = app(InterpretationPdfService::class)->html($study, collect([$this->current($study, $service)]));

        $this->assertStringContainsString("Nódulo &lt; 5 mm &amp; quiste &gt;3 cm<br>\nsegunda línea", $html);
        $this->assertStringContainsString('<span class="label">Hallazgos</span>', $html);
    }

    public function test_corregir_un_reporte_html_aprobado_es_una_version_nueva(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $service = $this->service('Abdomen superior');
        $study = $this->study([$service], $medico);
        $reporte = $this->htmlReport($study, $service, self::REPORTE_HTML, $medico);

        $this->saveReport($medico, $study, $service, "TÉCNICA: Cortes axiales.\n\nAddendum: quiste simple.")
            ->assertSessionHasNoErrors();

        // La original queda intacta: mismo HTML, aprobada, con su fecha; solo sale de vigencia (NULL).
        $raw = DB::table('interpretations')->where('id', $reporte->id)->first();
        $this->assertSame(self::REPORTE_HTML, $raw->text);
        $this->assertSame(StudyStatus::APROBADO->value, (int) $raw->status);
        $this->assertSame('2024-06-10 12:30:00', (string) $raw->approved_at);
        $this->assertNull($raw->is_current);

        $current = $this->current($study, $service);
        $this->assertSame(2, (int) $current->version);
        $this->assertSame(StudyStatus::EN_REVISION->value, (int) $current->status);
        $this->assertStringContainsString('Addendum', $current->text);
    }

    public function test_un_reporte_aprobado_no_se_vuelve_a_aprobar(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $otro = $this->user(UserRole::MEDICO);
        $service = $this->service('Abdomen superior');
        $study = $this->study([$service], $medico);
        $reporte = $this->htmlReport($study, $service, self::REPORTE_HTML, $otro);

        $this->approveReport($medico, $reporte)->assertSessionHas('error');

        $reporte->refresh();
        $this->assertSame((int) $otro->id, (int) $reporte->approved_by, 'La firma original no se reemplaza.');
        $this->assertSame('2024-06-10 12:30:00', $reporte->approved_at->format('Y-m-d H:i:s'));
        $this->assertDatabaseMissing('document_seals', ['sealable_id' => $reporte->id]);
    }

    public function test_solo_se_aprueba_la_version_vigente(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $service = $this->service('Tórax simple');
        $study = $this->study([$service], $medico);
        $this->saveReport($medico, $study, $service, 'v1');
        $v1 = $this->current($study, $service);
        $this->saveReport($medico, $study, $service, 'v2');

        $this->approveReport($medico, $v1)->assertSessionHas('error');

        $this->assertSame(StudyStatus::EN_REVISION->value, (int) $v1->fresh()->status);
        $this->assertSame(0, Interpretation::where('status', StudyStatus::APROBADO->value)->count());
    }
}

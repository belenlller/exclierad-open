<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Mail\InterpretationResultMail;
use App\Mail\PortalAccessLinkMail;
use App\Models\Branch;
use App\Models\Emisor;
use App\Models\Interpretation;
use App\Models\Payment;
use App\Models\Study;
use App\Services\InterpretationPdfService;
use App\Support\Impresos\Pdf;
use App\Support\Impresos\PrintBrand;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CajaFixtures;
use Tests\TestCase;

/**
 * Impresos v2: sistema común de membrete y pie (App\Support\Impresos, resources/views/impresos). Todo
 * impreso lleva el logotipo o nombre de la SEDE, su razón social y contacto, hora de emisión, pie con
 * licencia o aviso COFEPRIS y responsable sanitario (de la sede o, si no tiene, de la marca; nunca
 * mezclados ni inventados), aviso de privacidad, y QR al portal solo donde la sede tiene ese módulo.
 * Los PDF llevan «Página X de Y». Todos los datos son ficticios.
 */
class ImpresosV2Test extends TestCase
{
    use CajaFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCaja();
        config([
            'brand.clinic_name' => 'Clínica Ficticia',
            'brand.tagline' => 'Lema ficticio',
            'brand.legal_name' => 'Imagen Ficticia, S.A. de C.V.',
            'brand.tax_id' => 'FIC010101AA1',
            'brand.address' => 'Av. Marca 1, Ciudad Ficticia',
            'brand.contact_phone' => '(000) 000 0000',
            'brand.schedule' => 'L–V 8:00–18:00',
            'brand.website' => 'clinica-ficticia.test',
            'brand.document_place' => 'Ciudad Ficticia',
            'brand.sanitary_license' => '00 RX 00 000 000',
            'brand.sanitary_responsible' => 'Dra. Responsable de la Marca',
            'brand.sanitary_responsible_specialty' => 'Especialidad de la Marca',
            'brand.sanitary_responsible_license' => '1111111',
            'brand.sanitary_responsible_specialty_license' => '2222222',
            'brand.privacy_url' => 'clinica-ficticia.test/privacidad',
            'brand.logo_path' => '',
        ]);
    }

    /** Sede con ficha y datos sanitarios propios (ficticios). */
    private function sedeConDatos(array $extra = []): Branch
    {
        return Branch::create([
            'name' => 'Sede Ficticia Dos', 'short_name' => 'SF2', 'code' => 'SF2',
            'address' => 'Calle Sede 2, Ciudad Ficticia', 'phone' => '(111) 111 1111', 'schedule_text' => 'L–S 7:00–15:00',
            'sanitary_license_kind' => 'aviso', 'sanitary_license' => 'AVISO-FICTICIO-9',
            'sanitary_responsible' => 'Dr. Responsable de la Sede', 'sanitary_responsible_specialty' => 'Especialidad Ficticia',
            'sanitary_responsible_license' => '3333333', 'sanitary_responsible_specialty_license' => '4444444',
            ...$extra,
        ]);
    }

    private function section(string $html, string $id): string
    {
        $node = HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById($id);
        $this->assertNotNull($node, "Falta #{$id}.");

        return preg_replace('/\s+/u', ' ', $node->textContent);
    }

    /** Reporte aprobado de un estudio en la sede dada. */
    private function approvedStudy(Branch $branch): Study
    {
        $medico = $this->makeUser(UserRole::MEDICO, branch: $branch);
        $study = $this->makeStudy([[$this->makeType('Tórax ficticio'), 500]], status: StudyStatus::APROBADO, branch: $branch);
        Interpretation::create([
            'study_id' => $study->id, 'study_type_id' => $study->costs->first()->study_type_id, 'user_id' => $medico->id,
            'text' => '<p>Sin alteraciones.</p>', 'is_current' => true, 'version' => 1, 'kind' => 'oficial',
            'status' => StudyStatus::APROBADO->value, 'approved_at' => '2026-06-10 12:30:00', 'approved_by' => $medico->id,
        ]);

        return $study->fresh();
    }

    public function test_print_brand_recarga_una_sede_cargada_a_medias_y_pone_sus_datos_en_bloque(): void
    {
        $sede = $this->sedeConDatos();
        $parcial = Branch::select('id', 'name')->findOrFail($sede->id);

        $doc = PrintBrand::for($parcial);

        $this->assertSame('Clínica Ficticia', $doc->name());
        $this->assertSame('Sede Ficticia Dos', $doc->branchLabel());
        $this->assertSame('Imagen Ficticia, S.A. de C.V. · RFC FIC010101AA1', $doc->legalLine());
        $this->assertSame('Calle Sede 2, Ciudad Ficticia · Tel. (111) 111 1111 · Horario: L–S 7:00–15:00 · clinica-ficticia.test', $doc->contactLine());
        $this->assertSame('Aviso de funcionamiento COFEPRIS AVISO-FICTICIO-9', $doc->licenseLine());
        $this->assertSame('Responsable sanitario: Dr. Responsable de la Sede, Especialidad Ficticia, cédula profesional 3333333, cédula de especialidad 4444444', $doc->responsibleLine());
        $this->assertStringNotContainsString('Marca', $doc->sanitaryLine(), 'Los datos sanitarios no se mezclan con los de la marca.');
        $this->assertSame('Ciudad Ficticia, a 10 de junio de 2026', $doc->placeAndDate(\Carbon\Carbon::parse('2026-06-10')));

        // Sin datos propios, la sede principal usa los de la marca y no lleva etiqueta de sucursal.
        $this->branch->update(['is_main' => true]);
        $main = PrintBrand::for($this->branch->fresh());
        $this->assertSame('', $main->branchLabel());
        $this->assertSame('Licencia sanitaria 00 RX 00 000 000', $main->licenseLine());
        $this->assertStringContainsString('Dra. Responsable de la Marca', $main->responsibleLine());
        $this->assertStringContainsString('Aviso de privacidad: clinica-ficticia.test/privacidad', $main->privacyLine());
    }

    public function test_en_caja_el_emisor_fiscal_manda_sobre_la_identidad_pero_no_sobre_lo_sanitario(): void
    {
        $sede = $this->sedeConDatos();
        $emisor = Emisor::create([
            'name' => 'Emisor Ficticio', 'razon_social' => 'Emisor Ficticio Dos SA de CV', 'rfc' => 'EFD010101AA3',
            'regimen_fiscal' => '601', 'codigo_postal' => '31000', 'calle' => 'Fiscal', 'num_ext' => '9', 'municipio' => 'Ficticio',
            'telefono' => '6143333333', 'facturapi_organization_id' => 'org_ficticia', 'active' => true,
        ]);

        $doc = PrintBrand::forCaja($sede, $emisor);

        $this->assertSame('Emisor Ficticio Dos SA de CV · RFC EFD010101AA3', $doc->legalLine());
        $this->assertStringContainsString('Fiscal 9, Ficticio, C.P. 31000 · Tel. 6143333333', $doc->contactLine());
        $this->assertSame('Aviso de funcionamiento COFEPRIS AVISO-FICTICIO-9', $doc->licenseLine());
    }

    public function test_los_pdf_llevan_pagina_x_de_y_estampada_en_cada_hoja(): void
    {
        $html = '<html><body>'.str_repeat('<p>Renglón de relleno para pasar de hoja.</p>', 160).'</body></html>';

        $output = Pdf::fromHtml($html)->output();

        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $output, $streams);
        $pages = collect($streams[1])->map(fn ($raw) => @gzuncompress($raw) ?: $raw)->filter(fn ($t) => str_contains($t, 'gina '))->values();
        $this->assertGreaterThanOrEqual(2, $pages->count(), 'Varias hojas, todas numeradas.');
        // Helvetica va en WinAnsi: «Página» queda como «P\xe1gina» en el flujo; se busca lo que no cambia.
        $pages->each(fn ($t, $i) => $this->assertStringContainsString('gina '.($i + 1).' de '.$pages->count(), $t));
    }

    public function test_el_reporte_lleva_membrete_de_la_sede_emision_y_qr_solo_con_portal(): void
    {
        $conPortal = $this->sedeConDatos();
        $sinPortal = $this->sedeConDatos(['name' => 'Sede Sin Portal', 'short_name' => 'SSP', 'code' => 'SSP', 'modules' => ['agenda', 'worklist', 'interpretacion']]);
        $service = app(InterpretationPdfService::class);

        $study = $this->approvedStudy($conPortal);
        $html = $service->html($study, $service->currentFor($study));
        $head = $this->section($html, 'membrete');
        foreach (['REPORTE DE INTERPRETACIÓN', 'Clínica Ficticia', 'Sede Ficticia Dos', 'Calle Sede 2, Ciudad Ficticia', 'Emitido el '.now()->format('d/m/Y'),
            'Ciudad Ficticia, a 10 de junio de 2026', "Folio #{$study->id}", 'Prueba Paciente', 'Tórax ficticio', 'SF2'] as $expected) {
            $this->assertStringContainsString($expected, $head, $expected);
        }
        $foot = $this->section($html, 'pie');
        $this->assertStringContainsString('Aviso de funcionamiento COFEPRIS AVISO-FICTICIO-9', $foot);
        $this->assertStringContainsString('Escanee el código', $foot);
        $this->assertStringContainsString('data:image/svg+xml;base64,', $html, 'QR al portal.');

        $study = $this->approvedStudy($sinPortal);
        $html = $service->html($study, $service->currentFor($study));
        $this->assertStringNotContainsString('data:image/svg+xml', $html, 'Sin módulo de portal no hay QR.');
        $this->assertStringNotContainsString('Escanee', $html);
        $this->assertStringContainsString('Sede Sin Portal', $this->section($html, 'membrete'));
    }

    public function test_nota_de_venta_y_corte_llevan_membrete_pie_sanitario_y_emision(): void
    {
        // La unidad es la Matriz: sin datos propios usa los sanitarios de la marca (BX-17).
        $this->branch->update(['is_main' => true]);
        $cajero = $this->makeUser();
        $this->pay($cajero, $this->makeStudy([1000]), ['payment_method' => 'efectivo', 'amount_tendered' => 1160])->assertSessionHasNoErrors();
        $payment = Payment::latest('id')->firstOrFail();

        $nota = $this->actingAs($cajero)->get(route('payments.receipt', $payment->id))->assertOk()->getContent();
        foreach (['NOTA DE VENTA', 'Clínica Ficticia', 'Imagen Ficticia, S.A. de C.V. · RFC FIC010101AA1', 'Emitido el', 'Licencia sanitaria 00 RX 00 000 000',
            'Responsable sanitario: Dra. Responsable de la Marca', 'Aviso de privacidad: clinica-ficticia.test/privacidad', 'no es un comprobante fiscal'] as $text) {
            $this->assertStringContainsString($text, $nota, $text);
        }
        $this->assertSame(2, substr_count($nota, 'Licencia sanitaria 00 RX 00 000 000'), 'El pie va en el original y en la copia.');

        $corte = $this->actingAs($cajero)->get(route('corte.sheet', ['fecha' => now()->toDateString()]))->assertOk()->getContent();
        foreach (['CORTE DEL DÍA', 'Clínica Ficticia', 'Emitido el', 'Responsable sanitario: Dra. Responsable de la Marca', 'Recibe (supervisor de caja)'] as $text) {
            $this->assertStringContainsString($text, $corte, $text);
        }
    }

    public function test_nota_de_venta_y_corte_no_llevan_la_leyenda_de_documento_clinico(): void
    {
        // Inventario del demo (2026-11-23): la nota de venta decía «Documento clínico… NOM-004».
        config(['brand.legal_footer' => 'Documento clínico ficticio conforme a la NOM-004.']);
        $this->branch->update(['is_main' => true]);
        $cajero = $this->makeUser();
        $this->pay($cajero, $this->makeStudy([1000]), ['payment_method' => 'efectivo', 'amount_tendered' => 1160])->assertSessionHasNoErrors();
        $payment = Payment::latest('id')->firstOrFail();

        $nota = $this->actingAs($cajero)->get(route('payments.receipt', $payment->id))->assertOk()->getContent();
        $this->assertStringNotContainsString('NOM-004', $nota);
        $this->assertStringContainsString('Nota de venta '.$payment->fresh()->receipt_folio, $nota);

        $corte = $this->actingAs($cajero)->get(route('corte.sheet', ['fecha' => now()->toDateString()]))->assertOk()->getContent();
        $this->assertStringNotContainsString('NOM-004', $corte);

        // Un documento clínico sí la lleva, y en el demo la leyenda de demostración sale también en la nota.
        $this->assertSame('Documento clínico ficticio conforme a la NOM-004.', \App\Support\Impresos\PrintBrand::forCaja($this->branch, null)->legalFooter());
        config(['demo.red' => true]);
        $this->assertStringContainsString(\App\Support\DemoLegend::PDF_WATERMARK,
            \App\Support\Impresos\PrintBrand::forCaja($this->branch, null)->legalFooter(clinical: false));
    }

    public function test_la_ficha_del_portal_lleva_el_membrete_de_la_sede_y_sigue_sin_credenciales(): void
    {
        $sede = $this->sedeConDatos();
        $study = $this->approvedStudy($sede);
        $recepcion = $this->makeUser(UserRole::RECEPCION, branch: $sede);

        $html = $this->actingAs($recepcion)->post(route('studies.links.ficha', $study->id))->assertOk()->getContent();

        foreach (['ACCESO A RESULTADOS', 'Sede Ficticia Dos', 'Calle Sede 2, Ciudad Ficticia', 'Aviso de funcionamiento COFEPRIS AVISO-FICTICIO-9',
            'fecha de nacimiento', '<svg'] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
        $this->assertStringNotContainsString('05/05/1985', $html, 'La ficha no imprime la fecha de nacimiento.');
        $this->assertDoesNotMatchRegularExpression('/(usuario|contrase(ñ|n)a)\s*(es)?\s*:\s*\d/iu', $html);
    }

    public function test_los_correos_llevan_el_lema_y_el_pie_de_la_marca_en_vez_de_un_giro_fijo(): void
    {
        $study = $this->approvedStudy($this->branch);
        $interpretation = Interpretation::where('study_id', $study->id)->firstOrFail();

        $resultados = (new InterpretationResultMail($interpretation, 'https://portal.ficticio.test/resultados/ver/x'))->render();
        $enlace = (new PortalAccessLinkMail($study->patient, 'https://portal.ficticio.test/resultados/t/x', now()->addDay()))->render();

        foreach ([$resultados, $enlace] as $html) {
            $this->assertStringContainsString('Lema ficticio', $html);
            $this->assertStringNotContainsString('Diagnóstico por imagen', $html, 'Cada instancia es un centro distinto: nada escrito a mano.');
            $this->assertStringContainsString('Av. Marca 1, Ciudad Ficticia · Tel. (000) 000 0000', $html);
            $this->assertStringContainsString('href="clinica-ficticia.test/privacidad"', $html);
        }
    }
}

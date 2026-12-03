<?php

namespace Tests\Feature\Matriz2;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\PatientDocument;
use App\Services\InterpretationPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Matriz 2, renglones 24, 61 y 62: documentos del paciente (HL7 CDA con PDF anexo, PDF, JPG, PNG,
 * HTML, XML, TXT, DOC y RTF) con visor seguro y sourcePatientInfo de XDS. Datos ficticios.
 */
class DocumentosPacienteTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Count 0/Kids[]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.uploads_disk' => 'local']);
    }

    private function cda(string $body): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><ClinicalDocument xmlns="urn:hl7-org:v3">'
            .'<code code="18748-4" displayName="Diagnostic imaging study"/><title>Informe externo de tomografía</title>'
            .'<effectiveTime value="20240315103000"/>'
            .'<recordTarget><patientRole><id extension="EXP-9001" root="2.16.840.1.113883.3.9999"/>'
            .'<addr><streetAddressLine>Calle Ficticia 10</streetAddressLine><city>Ciudad Demo</city><state>Estado Demo</state><postalCode>01000</postalCode><country>MX</country></addr>'
            .'<patient><name><given>Ana</given><given>Lucía</given><family>Ejemplo</family></name>'
            .'<administrativeGenderCode code="F"/><birthTime value="19800102"/></patient></patientRole></recordTarget>'
            .'<author><assignedAuthor><assignedPerson><name>Dra. Autora Ficticia</name></assignedPerson></assignedAuthor></author>'
            .'<component>'.$body.'</component></ClinicalDocument>';
    }

    private function upload($user, $study, string $name, string $content, array $extra = [])
    {
        return $this->actingAs($user)->post(route('informes.documents.store', $study->patient_id),
            ['file' => UploadedFile::fake()->createWithContent($name, $content)] + $extra, ['Accept' => 'application/json']);
    }

    private function case(): array
    {
        $medico = $this->user(UserRole::MEDICO);
        $service = $this->service('TC de abdomen');
        $study = $this->study([$service], $medico);

        return [$medico, $service, $study];
    }

    public function test_cda_con_pdf_anexo_y_datos_del_paciente_xds(): void
    {
        [$medico, , $study] = $this->case();
        $cda = $this->cda('<nonXMLBody><text mediaType="application/pdf" representation="B64">'.base64_encode(self::PDF).'</text></nonXMLBody>');
        $res = $this->upload($medico, $study, 'externo.xml', $cda)->assertCreated();
        $this->assertSame('cda', $res->json('document.format'));
        $this->assertSame('Informe externo de tomografía', $res->json('document.title'));
        $this->assertSame('EXP-9001^^^&2.16.840.1.113883.3.9999&ISO', $res->json('document.source_patient_info.PID-3'));
        $this->assertSame('Ejemplo^Ana Lucía', $res->json('document.source_patient_info.PID-5'));
        $this->assertSame('19800102', $res->json('document.source_patient_info.PID-7'));
        $this->assertSame('F', $res->json('document.source_patient_info.PID-8'));
        $this->assertSame('Calle Ficticia 10^^Ciudad Demo^Estado Demo^01000^MX', $res->json('document.source_patient_info.PID-11'));
        $this->assertSame('2024-03-15', $res->json('document.document_date'));
        $id = $res->json('document.id');

        $this->actingAs($medico)->getJson(route('informes.documents.show', $id))->assertOk()
            ->assertJsonPath('view.kind', 'attachment')->assertJsonPath('document.has_attachment', true);
        $pdf = $this->actingAs($medico)->get(route('informes.documents.attachment', $id))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(self::PDF, $pdf->getContent());
        $this->assertGreaterThanOrEqual(2, AuditLog::where('action', 'PATIENT_DOCUMENT_VIEWED')->count());
    }

    public function test_cda_narrativo_se_muestra_saneado(): void
    {
        [$medico, , $study] = $this->case();
        $cda = $this->cda('<structuredBody><component><section><title>Hallazgos</title><text><paragraph>Hígado <content>normal</content>.</paragraph>'
            .'<list listType="ordered"><item>Uno</item></list><table><tbody><tr><td>Bazo</td><td>10 cm</td></tr></tbody></table>'
            .'<renderMultiMedia referencedObject="x"/>&lt;script&gt;alert(1)&lt;/script&gt;</text></section></component></structuredBody>');
        $id = $this->upload($medico, $study, 'narrativo.xml', $cda)->assertCreated()->json('document.id');
        $view = $this->actingAs($medico)->getJson(route('informes.documents.show', $id))->assertOk()->json('view');
        $this->assertSame('html', $view['kind']);
        $this->assertStringContainsString('<h3>Hallazgos</h3><p>Hígado normal.</p><ol><li>Uno</li></ol>', $view['html']);
        $this->assertStringContainsString('<td>10 cm</td>', $view['html']);
        $this->assertStringNotContainsString('<script', $view['html']);
    }

    public function test_html_xml_txt_y_binarios_con_su_visor_seguro(): void
    {
        [$medico, , $study] = $this->case();
        $html = $this->upload($medico, $study, 'nota.html', '<h1 onclick="x()">Nota</h1><script>alert(1)</script><img src="https://x.test/a.png"><p>Texto</p>')->assertCreated();
        $view = $this->actingAs($medico)->getJson(route('informes.documents.show', $html->json('document.id')))->json('view');
        $this->assertSame('<h1>Nota</h1><p>Texto</p>', $view['html']);
        $raw = $this->actingAs($medico)->get(route('informes.documents.file', $html->json('document.id')))->assertOk();
        $this->assertSame('application/octet-stream', $raw->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment', $raw->headers->get('Content-Disposition'));
        $this->assertStringContainsString('sandbox', $raw->headers->get('Content-Security-Policy'));

        $xml = $this->upload($medico, $study, 'datos.xml', '<?xml version="1.0"?><r><a>1</a></r>')->assertCreated();
        $this->assertSame('xml', $xml->json('document.format'));
        $this->assertStringContainsString("<r>\n  <a>1</a>\n</r>", $this->actingAs($medico)->getJson(route('informes.documents.show', $xml->json('document.id')))->json('view.text'));
        // XXE y expansión de entidades: se rechazan.
        $this->upload($medico, $study, 'xxe.xml', '<?xml version="1.0"?><!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><r>&x;</r>')->assertStatus(422);
        // El mismo DOCTYPE en UTF-16 (el filtro de texto no lo ve) tampoco entra.
        $utf16 = "\xFF\xFE".mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE r [<!ENTITY x "y">]><r>&x;</r>', 'UTF-16LE', 'UTF-8');
        $this->upload($medico, $study, 'utf16.xml', $utf16)->assertStatus(422);
        $this->assertNull(\App\Domain\Informes\Documents\CdaReader::load(mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE r><r/>', 'UTF-16', 'UTF-8')));

        $txt = $this->upload($medico, $study, 'nota.txt', "Renglón uno\nRenglón dos <b>")->assertCreated();
        $this->assertSame("Renglón uno\nRenglón dos <b>", $this->actingAs($medico)->getJson(route('informes.documents.show', $txt->json('document.id')))->json('view.text'));

        $pdf = $this->upload($medico, $study, 'orden.pdf', self::PDF)->assertCreated();
        $this->actingAs($medico)->get(route('informes.documents.file', $pdf->json('document.id')))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        $img = imagecreatetruecolor(4, 4);
        ob_start(); imagejpeg($img); $jpg = ob_get_clean();
        $j = $this->upload($medico, $study, 'foto.jpg', $jpg)->assertCreated();
        $this->assertSame('jpg', $j->json('document.format'));
        $this->assertStringContainsString('sandbox', $this->actingAs($medico)->get(route('informes.documents.file', $j->json('document.id')))->headers->get('Content-Security-Policy'));

        // El formato se decide por el contenido: un texto disfrazado de DOC, de PNG o un binario no entran.
        $this->upload($medico, $study, 'falso.doc', 'solo texto')->assertStatus(422);
        $this->upload($medico, $study, 'falso.png', 'solo texto')->assertStatus(422);
        $this->upload($medico, $study, 'programa.exe', "MZ\x90\x00\x03")->assertStatus(422);
        // Sin CDA, sourcePatientInfo sale del paciente del sistema.
        $this->assertSame('Ficticio Prueba^Paciente', $txt->json('document.source_patient_info.PID-5'));
        $this->assertSame('19750505', $txt->json('document.source_patient_info.PID-7'));
    }

    public function test_rtf_y_doc_se_convierten_con_la_herramienta_nativa(): void
    {
        if (! is_executable((string) config('informes.documentos.textutil'))) {
            $this->markTestSkipped('Sin textutil (solo macOS).');
        }
        [$medico, , $study] = $this->case();
        $rtf = '{\rtf1\ansi{\fonttbl\f0 Helvetica;}\f0\b Hallazgo\b0  en el RTF.\par}';
        $id = $this->upload($medico, $study, 'informe.rtf', $rtf)->assertCreated()->json('document.id');
        $view = $this->actingAs($medico)->getJson(route('informes.documents.show', $id))->json('view');
        $this->assertSame('html', $view['kind']);
        $this->assertStringContainsString('Hallazgo', $view['html']);
        $this->assertStringContainsString('en el RTF.', $view['html']);
        $this->assertStringNotContainsString('<style', $view['html']);

        // Un DOC real, hecho con la misma herramienta a partir del RTF.
        $tmp = sys_get_temp_dir().'/prueba-'.uniqid();
        mkdir($tmp);
        file_put_contents("$tmp/a.rtf", $rtf);
        exec(escapeshellarg(config('informes.documentos.textutil')).' -convert doc -output '.escapeshellarg("$tmp/a.doc").' '.escapeshellarg("$tmp/a.rtf"));
        $doc = (string) @file_get_contents("$tmp/a.doc");
        @unlink("$tmp/a.rtf"); @unlink("$tmp/a.doc"); @rmdir($tmp);
        $this->assertStringStartsWith("\xD0\xCF\x11\xE0", $doc, 'textutil escribió un DOC (OLE)');
        $id = $this->upload($medico, $study, 'informe.doc', $doc)->assertCreated()->json('document.id');
        $this->assertStringContainsString('Hallazgo', $this->actingAs($medico)->getJson(route('informes.documents.show', $id))->json('view.html'));
    }

    public function test_quien_puede_subir_ver_y_enlazar(): void
    {
        [$medico, $service, $study] = $this->case();
        $recepcion = $this->user(UserRole::RECEPCION);
        $id = $this->upload($recepcion, $study, 'orden.pdf', self::PDF, ['study_id' => $study->id, 'title' => 'Orden médica escaneada'])->assertCreated()->json('document.id');
        $this->assertSame(1, AuditLog::where('action', 'PATIENT_DOCUMENT_UPLOADED')->count());

        $this->upload($this->user(UserRole::DEPENDENCIA), $study, 'x.pdf', self::PDF)->assertForbidden();
        $this->upload($this->user(UserRole::CAPTURISTA), $study, 'x.pdf', self::PDF)->assertForbidden();
        $this->actingAs($this->user(UserRole::DOCTOR_EXTERNO))->getJson(route('informes.documents.show', $id))->assertNotFound();
        $this->actingAs($this->user(UserRole::DOCTOR_EXTERNO))->getJson(route('informes.documents', $study->patient_id))->assertNotFound();
        $this->actingAs($recepcion)->getJson(route('informes.documents', $study->patient_id))->assertOk()->assertJsonPath('documents.0.title', 'Orden médica escaneada');

        // Enlazar al informe: quien escribe informes; Recepción no.
        $this->actingAs($recepcion)->postJson(route('informes.documents.link', $id), ['linked' => true])->assertForbidden();
        $this->actingAs($medico)->postJson(route('informes.documents.link', $id), ['linked' => true])->assertOk()->assertJsonPath('document.linked_to_report', true);
        $sinEstudio = $this->upload($medico, $study, 'suelto.txt', 'Documento histórico')->json('document.id');
        $this->actingAs($medico)->postJson(route('informes.documents.link', $sinEstudio), ['linked' => true])->assertStatus(422);

        $this->saveReport($medico, $study, $service, 'Hallazgos.');
        $html = app(InterpretationPdfService::class)->html($study->fresh(), collect([$this->current($study, $service)]));
        $this->assertStringContainsString('Documentos asociados al informe', $html);
        $this->assertStringContainsString('Orden médica escaneada (PDF)', $html);
        $this->assertSame(1, PatientDocument::where('linked_to_report', true)->count());
    }
}

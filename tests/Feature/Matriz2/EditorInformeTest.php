<?php

namespace Tests\Feature\Matriz2;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Interpretation;
use App\Models\ReportImage;
use App\Models\Setting;
use App\Services\InterpretationPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Matriz 2, renglones 60 y 69: editor profesional del informe (HTML saneado, tablas, encabezados,
 * imágenes clave del estudio), exportación a Word con el membrete y formato del informe editable.
 */
class EditorInformeTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.uploads_disk' => 'local']);
        Setting::flushCache();
    }

    private function png(int $w = 40, int $h = 30): UploadedFile
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 20, 120, 110));
        ob_start();
        imagepng($img);
        // Un bloque tEXt con «datos del paciente» que la recodificación debe quitar.
        $bytes = ob_get_clean();
        $chunk = 'tEXt'.'Comment'."\0".'PACIENTE FICTICIO 123';
        $text = pack('N', strlen($chunk) - 4).$chunk.pack('N', crc32($chunk));
        $bytes = substr($bytes, 0, 33).$text.substr($bytes, 33);

        return UploadedFile::fake()->createWithContent('captura.png', $bytes);
    }

    private function upload($user, $study): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user)->post(route('informes.images.store', $study->id), ['image' => $this->png()], ['Accept' => 'application/json']);
    }

    public function test_el_html_del_editor_se_guarda_saneado_y_solo_con_imagenes_del_estudio(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $service = $this->service('Tórax PA');
        $study = $this->study([$service], $medico);
        $other = $this->study([$service], $medico);
        $own = ReportImage::find($this->upload($medico, $study)->assertCreated()->json('id'));
        $foreign = ReportImage::find($this->upload($medico, $other)->assertCreated()->json('id'));

        $html = '<h2>Hallazgos</h2><p style="text-align: center" onclick="x()">Texto <strong>clave</strong></p>'
            .'<table><tbody><tr><th colspan="1"><p>Lesión</p></th><td><p>12 mm</p></td></tr></tbody></table>'
            .'<script>alert(1)</script><img src="https://externo.test/a.png"><img src="javascript:alert(1)">'
            .'<img src="/informes/imagenes/'.$own->id.'" alt="Clave" onerror="x()"><img src="/informes/imagenes/'.$foreign->id.'">';
        $this->saveReport($medico, $study, $service, $html)->assertSessionHasNoErrors();

        $text = $this->current($study, $service)->text;
        $this->assertStringContainsString('<h2>Hallazgos</h2>', $text);
        $this->assertStringContainsString('<p style="text-align:center">Texto <strong>clave</strong></p>', $text);
        $this->assertStringContainsString('<th><p>Lesión</p></th>', $text);
        $this->assertStringContainsString('<img src="/informes/imagenes/'.$own->id.'" alt="Clave">', $text);
        $this->assertStringNotContainsString('/informes/imagenes/'.$foreign->id, $text, 'La imagen de otro estudio no entra');
        foreach (['script', 'onclick', 'onerror', 'externo.test', 'javascript:'] as $bad) {
            $this->assertStringNotContainsString($bad, $text);
        }
    }

    public function test_un_html_sin_texto_ni_imagenes_se_rechaza(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $service = $this->service('Tórax PA');
        $study = $this->study([$service], $medico);
        $this->saveReport($medico, $study, $service, '<p></p><script>x</script>')->assertSessionHasErrors('text');
        $this->assertNull($this->current($study, $service));
    }

    public function test_imagen_clave_quien_sube_quien_ve_y_se_quitan_metadatos(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $service = $this->service('Tórax PA');
        $study = $this->study([$service], $medico);

        $this->upload($this->user(UserRole::RECEPCION), $study)->assertForbidden();
        $this->upload($this->user(UserRole::TECNICO), $study)->assertForbidden();
        $this->actingAs($medico)->post(route('informes.images.store', $study->id),
            ['image' => UploadedFile::fake()->createWithContent('falsa.png', 'no soy imagen')], ['Accept' => 'application/json'])
            ->assertStatus(422);

        $res = $this->upload($medico, $study)->assertCreated();
        $image = ReportImage::findOrFail($res->json('id'));
        $this->assertSame('/informes/imagenes/'.$image->id, $res->json('src'));
        $bytes = Storage::disk('local')->get($image->path);
        $this->assertStringStartsWith("\x89PNG", $bytes);
        $this->assertStringNotContainsString('PACIENTE FICTICIO', $bytes, 'GD recodifica y quita los bloques de texto');
        $this->assertSame(1, AuditLog::where('action', 'REPORT_IMAGE_ADDED')->count());

        $this->actingAs($medico)->get(route('informes.images.show', $image->id))->assertOk()
            ->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($this->user(UserRole::RECEPCION))->get(route('informes.images.show', $image->id))->assertOk();
        // Un médico externo ligado a otra cosa (sin el estudio asignado) no la ve.
        $this->actingAs($this->user(UserRole::DOCTOR_EXTERNO))->get(route('informes.images.show', $image->id))->assertNotFound();
        $this->actingAs($this->user(UserRole::CAPTURISTA))->get(route('informes.images.show', $image->id))->assertForbidden();
    }

    public function test_pdf_y_word_llevan_el_formato_las_tablas_y_la_imagen_clave(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $service = $this->service('Abdomen');
        $study = $this->study([$service], $medico);
        $img = ReportImage::find($this->upload($medico, $study)->json('id'));
        $this->saveReport($medico, $study, $service, '<h2>Hígado</h2><p>Sin <em>lesiones</em>.</p><table><tbody><tr><td><p>Bazo</p></td><td><p>10 cm</p></td></tr></tbody></table>'
            .'<img src="/informes/imagenes/'.$img->id.'" alt="Clave">');
        $report = $this->current($study, $service);

        $html = app(InterpretationPdfService::class)->html($study->fresh(), collect([$report]));
        $this->assertStringContainsString('<h2>Hígado</h2>', $html);
        $this->assertStringContainsString('<td><p>10 cm</p></td>', $html);
        $this->assertStringContainsString('src="data:image/png;base64,', $html);
        $this->assertStringNotContainsString('/informes/imagenes/', $html);

        // Word: el borrador lo baja quien edita; Recepción, solo lo aprobado.
        $this->actingAs($this->user(UserRole::RECEPCION))->get(route('informes.docx', $report->id))->assertForbidden();
        $res = $this->actingAs($medico)->get(route('informes.docx', $report->id))->assertOk();
        $this->assertStringContainsString('wordprocessingml', $res->headers->get('Content-Type'));
        $xml = $this->docxXml($res);
        $this->assertStringContainsString('Hígado', $xml['word/document.xml']);
        $this->assertStringContainsString('10 cm', $xml['word/document.xml']);
        $this->assertStringContainsString('<w:tbl>', $xml['word/document.xml']);
        $this->assertStringContainsString('BORRADOR', $xml['word/document.xml']);
        $this->assertTrue(collect(array_keys($xml))->contains(fn ($k) => str_starts_with($k, 'word/media/')), 'La imagen clave va dentro del .docx');
        $this->assertStringContainsString('Paciente', implode('', array_filter($xml, fn ($k) => str_starts_with($k, 'word/header'), ARRAY_FILTER_USE_KEY)));
        $this->assertSame(1, AuditLog::where('action', 'INTERPRETATION_DOCX_VIEW')->count());

        $this->approveReport($medico, $report)->assertSessionHas('success');
        $recepcion = $this->user(UserRole::RECEPCION);
        $xml = $this->docxXml($this->actingAs($recepcion)->get(route('informes.docx.study', $study->id))->assertOk());
        $this->assertStringNotContainsString('BORRADOR', $xml['word/document.xml']);
        $this->assertStringContainsString('Aprobado el', $xml['word/document.xml']);
    }

    public function test_formato_del_informe_editable_solo_por_quien_gestiona_catalogos(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        $medico = $this->user(UserRole::MEDICO);
        $payload = ['title' => 'Informe radiológico', 'body_pt' => 12, 'label_tecnica' => 'Técnica', 'label_hallazgos' => 'Descripción',
            'label_impresion' => 'Conclusión', 'show_authorship' => false, 'closing_note' => 'Nota de prueba al pie del informe.'];

        $this->actingAs($medico)->put(route('informes.formato.update'), $payload)->assertForbidden();
        $this->actingAs($medico)->get(route('informes.formato'))->assertForbidden();
        $this->actingAs($admin)->get(route('informes.formato'))->assertOk();
        $this->actingAs($admin)->put(route('informes.formato.update'), ['title' => ''] + $payload)->assertSessionHasErrors('title');
        $this->actingAs($admin)->put(route('informes.formato.update'), $payload)->assertSessionHas('success');
        $this->assertSame(1, AuditLog::where('action', 'REPORT_FORMAT_UPDATED')->count());

        Setting::flushCache();
        $service = $this->service('Cráneo');
        $study = $this->study([$service], $medico);
        $this->saveReport($medico, $study, $service, 'Texto llano.');
        $html = app(InterpretationPdfService::class)->html($study->fresh(), collect([$this->current($study, $service)]));
        $this->assertStringContainsString('INFORME RADIOLÓGICO', $html);
        $this->assertStringContainsString('Descripción', $html);
        $this->assertStringContainsString('font-size: 12px', $html);
        $this->assertStringContainsString('Nota de prueba al pie del informe.', $html);
        $this->assertStringNotContainsString('Reportado por', $html, 'Sin cuadro de autoría');
    }

    /** @return array<string, string> */
    private function docxXml($response): array
    {
        $file = $response->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($file) === true);
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $out[$name] = (string) $zip->getFromIndex($i);
        }
        $zip->close();

        return $out;
    }
}

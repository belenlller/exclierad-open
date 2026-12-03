<?php

namespace Tests\Feature\Informes;

use App\Domain\Informes\FormSchema;
use App\Enums\UserRole;
use App\Models\FormDefinition;
use App\Models\FormResponse;
use App\Models\ReportPacsSend;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Cédula 120 y 52, probadas de verdad con DCMTK: la plantilla estructurada sale como DICOM SR
 * (xml2dsr, leído con dsrdump) y, al firmar, el informe viaja al PACS por C-STORE (storescu) a un
 * storescp local en un puerto alto; lo recibido se revisa con dcmdump. Sin DCMTK, se omite.
 */
class DicomReportExportTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    private const STUDY_UID = '1.2.826.0.1.3680043.8.498.77001';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['xml2dsr', 'dsrdump', 'dcmencap', 'storescu', 'storescp', 'dcmdump'] as $tool) {
            if (! is_executable(rtrim((string) config('informes.dcmtk_bin'), '/').'/'.$tool)) {
                $this->markTestSkipped("DCMTK no está instalado ({$tool}).");
            }
        }
    }

    private function bin(string $tool): string
    {
        return rtrim((string) config('informes.dcmtk_bin'), '/').'/'.$tool;
    }

    /** Estudio de mastografía con plantilla estructurada contestada. */
    private function structuredCase(): array
    {
        $service = $this->service('Mastografía diagnóstica');
        $m = $this->user(UserRole::MEDICO);
        $study = $this->study([$service], $m);
        $study->update(['pacs_study_uid' => self::STUDY_UID]);
        $form = FormDefinition::create(['name' => 'Mastografía estructurada', 'purpose' => 'estructurada', 'study_type_id' => $service->id, 'active' => true,
            'fields' => FormSchema::normalizeFields([
                ['key' => 'tamano', 'label' => 'Tamaño de la lesión', 'type' => 'number', 'unit' => 'mm'],
                ['key' => 'birads', 'label' => 'Categoría BI-RADS', 'type' => 'select', 'options' => [['code' => '4A', 'label' => 'Sospecha baja']]],
                ['key' => 'mapa', 'label' => 'Localización', 'type' => 'anatomy', 'map' => 'mama'],
                ['key' => 'comentario', 'label' => 'Comentario', 'type' => 'text'],
            ])]);
        $this->actingAs($m)->postJson("/studies/{$study->id}/forms/{$form->id}", ['data' => [
            'tamano' => 8.5, 'birads' => '4A', 'mapa' => [['x' => 0.3, 'y' => 0.4, 'text' => 'Cuadrante superior externo']], 'comentario' => 'Márgenes no circunscritos',
        ]])->assertCreated();

        return [$service, $m, $study, FormResponse::firstOrFail()];
    }

    public function test_la_plantilla_estructurada_se_exporta_como_sr_valido(): void
    {
        [, $m, , $response] = $this->structuredCase();
        $res = $this->actingAs($m)->get("/form-responses/{$response->id}/sr")->assertOk();
        $this->assertSame('application/dicom', $res->headers->get('Content-Type'));
        $file = tempnam(sys_get_temp_dir(), 'sr').'.dcm';
        file_put_contents($file, $res->getContent());

        $dump = new Process([$this->bin('dsrdump'), '+Pc', $file]);
        $dump->run();
        unlink($file);
        $this->assertTrue($dump->isSuccessful(), $dump->getErrorOutput());
        $out = $dump->getOutput();
        $this->assertStringContainsString('Comprehensive SR Document', $out);
        $this->assertStringContainsString('(18748-4,LN,"Diagnostic Imaging Report")', $out);
        $this->assertStringContainsString('NUM:(TAMANO,99EXCLIE,"Tamaño de la lesión")="8.5" (mm,UCUM,"mm")', $out);
        $this->assertStringContainsString('CODE:(BIRADS,99EXCLIE,"Categoría BI-RADS")=(4A,99LOCAL,"Sospecha baja")', $out);
        $this->assertStringContainsString('"1) Cuadrante superior externo"', $out);
        $this->assertStringContainsString('FICTICIO PRUEBA^PACIENTE', $out);
    }

    public function test_al_firmar_el_informe_se_envia_al_pacs_por_c_store(): void
    {
        [$service, $m, $study] = $this->structuredCase();
        $this->saveReport($m, $study, $service, 'Nódulo de 8.5 mm en cuadrante superior externo.');

        $port = random_int(41000, 48999);
        $dir = storage_path('framework/testing/storescp-'.$port);
        File::ensureDirectoryExists($dir);
        $scp = new Process([$this->bin('storescp'), '-aet', 'PACSPRUEBA', '-od', $dir, '+xa', (string) $port]);
        $scp->start();
        try {
            $deadline = microtime(true) + 5;
            while (! @fsockopen('127.0.0.1', $port) && microtime(true) < $deadline) {
                usleep(100_000);
            }
            config(['informes.pacs_send' => ['enabled' => true, 'host' => '127.0.0.1', 'port' => $port,
                'called_aet' => 'PACSPRUEBA', 'calling_aet' => 'RISPRUEBA', 'timeout' => 10]]);

            $this->approveReport($m, $this->current($study, $service))->assertSessionMissing('error');

            $sends = ReportPacsSend::orderBy('id')->get();
            $this->assertSame(['PDF', 'SR'], $sends->pluck('kind')->all());
            $this->assertSame(['enviado', 'enviado'], $sends->pluck('status')->all(), (string) $sends->pluck('detail')->implode(' | '));

            $received = File::files($dir);
            $this->assertCount(2, $received);
            $dumps = collect($received)->map(function ($f) {
                $p = new Process([$this->bin('dcmdump'), $f->getPathname()]);
                $p->run();

                return $p->getOutput();
            })->implode("\n");
            $this->assertStringContainsString('=EncapsulatedPDFStorage', $dumps);
            $this->assertStringContainsString('=ComprehensiveSRStorage', $dumps);
            $this->assertSame(2, substr_count($dumps, '['.self::STUDY_UID.']'), 'Los dos objetos caen en el estudio del PACS');
            foreach ($sends as $s) {
                $this->assertStringContainsString('['.$s->sop_instance_uid.']', $dumps);
            }
            // El SR ya va verificado con el nombre de quien firmó.
            $this->assertStringContainsString('VERIFIED', $dumps);
        } finally {
            $scp->stop(1);
            File::deleteDirectory($dir);
        }
    }

    public function test_si_el_pacs_no_responde_queda_el_error_y_la_firma_se_conserva(): void
    {
        $service = $this->service('Tórax');
        $m = $this->user(UserRole::MEDICO);
        $study = $this->study([$service], $m);
        $this->saveReport($m, $study, $service, 'Normal.');
        config(['informes.pacs_send' => ['enabled' => true, 'host' => '127.0.0.1', 'port' => 1, 'called_aet' => 'X', 'calling_aet' => 'Y', 'timeout' => 2]]);

        $this->approveReport($m, $this->current($study, $service))->assertSessionMissing('error');
        $this->assertSame(11, (int) $this->current($study, $service)->status);
        $send = ReportPacsSend::firstOrFail();
        $this->assertSame('error', $send->status);
        $this->assertStringContainsString('storescu', $send->detail);
        // Reenvío manual: recepción no puede, el médico sí (y vuelve a fallar sin PACS).
        $this->actingAs($this->user(UserRole::RECEPCION))->postJson("/interpretations/{$send->interpretation_id}/pacs-sends")->assertForbidden();
        $this->actingAs($m)->postJson("/interpretations/{$send->interpretation_id}/pacs-sends")->assertOk();
        $this->assertSame(2, ReportPacsSend::count());
    }
}

<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\Study;
use App\Models\User;
use App\Services\InterpretationPdfService;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * P1 (evaluación funcional §2.4.1): formato del PDF de interpretación, como el del sistema
 * anterior pero sin sus credenciales. Carta vertical; membrete de página completa desde la marca;
 * lugar y fecha; ficha del paciente repetida en cada hoja; firma con especialidad y las dos
 * cédulas; pie con licencia sanitaria, responsable sanitario y aviso de privacidad; QR al portal
 * sin usuario ni contraseña. Variante «carta al médico». Todos los datos son ficticios.
 */
class InterpretationPdfFormatTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    /** Marca ficticia completa (en producción sale del .env, BRAND_*). */
    private function fullBrand(): void
    {
        config([
            'brand.clinic_name' => 'Clínica Ficticia',
            'brand.legal_name' => 'Imagen Ficticia, S.A. de C.V.',
            'brand.address' => 'Av. Inventada 123, Ciudad Ficticia',
            'brand.contact_phone' => '(000) 000 0000',
            'brand.schedule' => 'L–V 8:00–18:00',
            'brand.website' => 'clinica-ficticia.test',
            'brand.document_place' => 'Ciudad Ficticia, Edo.',
            'brand.sanitary_license' => '00 RX 00 000 000',
            'brand.sanitary_responsible' => 'Dra. Responsable Ficticia',
            'brand.sanitary_responsible_license' => '1111111',
            'brand.sanitary_responsible_specialty_license' => '2222222',
            'brand.privacy_url' => 'clinica-ficticia.test/privacidad',
        ]);
    }

    /** Estudio con médico que envía, paciente masculino y un reporte aprobado el 10/06/2024. */
    private function approvedCase(?User $radiologist = null): array
    {
        $radiologist ??= $this->user(UserRole::MEDICO);
        $service = $this->service('Tórax simple');
        $study = $this->study([$service], $radiologist);
        $study->update(['doctor_id' => Doctor::create(['name' => 'Dra. Referente Ficticia', 'active' => true])->id]);
        $study->patient->update(['gender' => 'M']);
        $report = $this->htmlReport($study, $service, '<p>Campos pulmonares limpios.</p>', $radiologist);

        return [$study->fresh(), $report, $radiologist];
    }

    private function section(string $html, string $id): string
    {
        $node = HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById($id);
        $this->assertNotNull($node, "Falta #{$id} en el PDF.");

        return preg_replace('/\s+/u', ' ', $node->textContent);
    }

    public function test_membrete_con_ficha_del_paciente_lugar_y_fecha(): void
    {
        $this->fullBrand();
        [$study, $report] = $this->approvedCase();

        $html = app(InterpretationPdfService::class)->html($study, collect([$report]));
        $head = $this->section($html, 'membrete');

        foreach (['Clínica Ficticia', 'Imagen Ficticia, S.A. de C.V.', 'Ciudad Ficticia, Edo., a 10 de junio de 2024',
            'Ficticio Prueba Paciente', '05/05/1975 · '.$study->patient->age.' años', 'Masculino', 'Tórax simple',
            'Dra. Referente Ficticia', "Folio #{$study->id}"] as $expected) {
            $this->assertStringContainsString($expected, $head);
        }
        // El membrete es fijo: dompdf lo repite en cada hoja.
        $this->assertMatchesRegularExpression('/#membrete\s*\{[^}]*position:fixed/', $html);
    }

    public function test_pie_con_contacto_cofepris_privacidad_y_qr_sin_credenciales(): void
    {
        $this->fullBrand();
        // Estudio de la Matriz: sin datos propios usa los sanitarios de la marca (BX-17).
        $this->branch->update(['is_main' => true]);
        [$study, $report] = $this->approvedCase();

        $html = app(InterpretationPdfService::class)->html($study, collect([$report]));
        $foot = $this->section($html, 'pie');

        foreach (['Av. Inventada 123, Ciudad Ficticia', 'Tel. (000) 000 0000', 'Horario: L–V 8:00–18:00', 'clinica-ficticia.test',
            'Licencia sanitaria 00 RX 00 000 000',
            'Responsable sanitario: Dra. Responsable Ficticia, cédula profesional 1111111, cédula de especialidad 2222222',
            'Sus datos personales y de salud son confidenciales', 'Aviso de privacidad: clinica-ficticia.test/privacidad',
            'Escanee el código para ver su estudio e interpretación. Enlace personal: le pedirá su fecha de nacimiento y vence el'] as $expected) {
            $this->assertStringContainsString($expected, $foot);
        }
        $this->assertMatchesRegularExpression('/#pie\s*\{[^}]*position:fixed/', $html);
        $this->assertStringContainsString('src="data:image/svg+xml;base64,', $html, 'QR al portal (result_tokens).');
        foreach (['contraseña', 'Su usuario', 'password'] as $credential) {
            $this->assertStringNotContainsStringIgnoringCase($credential, $html);
        }
    }

    public function test_sin_datos_en_la_marca_no_se_imprimen_lineas_vacias(): void
    {
        [$study, $report] = $this->approvedCase();

        $html = app(InterpretationPdfService::class)->html($study, collect([$report]));

        foreach (['Licencia sanitaria', 'Responsable sanitario', 'Horario:', 'Aviso de privacidad:'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
        $this->assertStringContainsString('10 de junio de 2024', $this->section($html, 'membrete'));
    }

    public function test_firma_con_especialidad_y_las_dos_cedulas_solo_si_existen(): void
    {
        $con = $this->user(UserRole::MEDICO);
        $con->update(['specialty' => 'Radiología e Imagen', 'professional_id' => '3333333', 'specialty_professional_id' => '4444444']);
        [$study, $report] = $this->approvedCase($con);

        $html = app(InterpretationPdfService::class)->html($study, collect([$report]));
        $this->assertStringContainsString('<p class="doctor-title">Radiología e Imagen</p>', $html);
        $this->assertStringContainsString('Cédula profesional: 3333333', $html);
        $this->assertStringContainsString('Cédula de especialidad: 4444444', $html);

        [$study2, $report2] = $this->approvedCase($this->user(UserRole::MEDICO));
        $sin = app(InterpretationPdfService::class)->html($study2, collect([$report2]));
        $this->assertStringNotContainsString('Cédula profesional:', $sin);
        $this->assertStringNotContainsString('Cédula de especialidad:', $sin);
        $this->assertStringNotContainsString('Radiología e Imagen', $sin, 'Sin especialidad capturada no se inventa una.');
    }

    public function test_carta_vertical_y_ficha_del_paciente_en_cada_hoja(): void
    {
        [$study, $report] = $this->approvedCase();
        $report->text = str_repeat('<p>Hallazgo descriptivo largo para llenar varias hojas del reporte.</p>', 120);

        $pdf = app(InterpretationPdfService::class)->buildForStudy($study, collect([$report]));
        $this->assertSame([0.0, 0.0, 612.0, 792.0], array_map('floatval', $pdf->getDomPDF()->getPaperSize()), 'Carta vertical.');

        $output = $pdf->output();
        $pages = preg_match_all('/\/Type\s*\/Page[^s]/', $output);
        $this->assertGreaterThanOrEqual(2, $pages);

        // Cada hoja tiene su flujo de contenido; en todos va el nombre del paciente (membrete fijo).
        // dompdf cierra cada flujo con «\nendstream» (sin «\r»): si la expresión aceptara un «\r» opcional antes,
        // se comería el último byte del flujo comprimido cuando ese byte es «\r» y la hoja no contaría (falla
        // intermitente, 2026-12-05).
        preg_match_all('/stream\r?\n(.*?)\nendstream/s', $output, $streams);
        $withPatient = collect($streams[1])
            ->map(fn ($raw) => @gzuncompress($raw) ?: $raw)
            ->filter(fn ($content) => str_contains($content, 'Ficticio Prueba Paciente'))
            ->count();
        $this->assertSame($pages, $withPatient, 'La ficha del paciente se repite en cada hoja.');
    }

    public function test_carta_al_medico(): void
    {
        [$study, $report, $radiologist] = $this->approvedCase();

        $html = app(InterpretationPdfService::class)->html($study, collect([$report]), toDoctor: true);
        // El nombre ya trae su título: no se antepone otro («Dr(a). Dra. …», inventario del 2026-11-23).
        $this->assertStringContainsString('<strong>Dra. Referente Ficticia</strong>', $html);
        $this->assertStringNotContainsString('Dr(a). Dra.', $html);
        $this->assertStringContainsString('<strong>Presente.-</strong>', $html);
        $this->assertStringNotContainsString('Presente.-', app(InterpretationPdfService::class)->html($study, collect([$report])));

        $this->actingAs($radiologist)->get(route('studies.interpretations.pdf', ['study' => $study->id, 'carta' => 'medico']))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $log = AuditLog::where('action', 'INTERPRETATION_PDF_VIEW')->where('study_id', $study->id)->latest('id')->first();
        $this->assertTrue($log->new_values['carta_medico']);
    }

    public function test_sin_medico_que_envia_la_carta_va_a_quien_corresponda(): void
    {
        [$study, $report] = $this->approvedCase();
        Study::whereKey($study->id)->update(['doctor_id' => null]);

        $html = app(InterpretationPdfService::class)->html($study->fresh(), collect([$report]), toDoctor: true);

        $this->assertStringContainsString('<strong>A quien corresponda</strong>', $html);
    }

    public function test_el_perfil_del_medico_guarda_especialidad_y_cedula_de_especialidad(): void
    {
        $admin = $this->user(UserRole::ADMIN);
        $medico = $this->user(UserRole::MEDICO);

        $this->actingAs($admin)->post(route('settings.users.store'), [
            'id' => $medico->id, 'name' => $medico->name, 'email' => $medico->email,
            'role' => UserRole::MEDICO->value, 'branch_id' => $medico->branch_id,
            'show_kpis' => false, 'active' => true,
            'professional_id' => '5555555', 'specialty' => 'Radiología e Imagen', 'specialty_professional_id' => '6666666',
        ])->assertSessionHasNoErrors();

        $medico->refresh();
        $this->assertSame('Radiología e Imagen', $medico->specialty);
        $this->assertSame('6666666', $medico->specialty_professional_id);
    }
}

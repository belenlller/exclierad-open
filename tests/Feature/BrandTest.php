<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Interpretation;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use App\Services\InterpretationPdfService;
use App\Support\Brand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * MARCA CONFIGURABLE (config/brand.php → helper brand() → prop Inertia `brand`).
 *
 * Sobre ExclieRAD se montan demos con la imagen de cada centro de imagen prospecto: el nombre del
 * centro, el del producto y el del proveedor salen de la marca, en pantallas e impresos. Si la
 * marca dice otra cosa, "ExclieRAD"/"Exclie" no deben asomar en el login ni en el PDF clínico.
 */
class BrandTest extends TestCase
{
    use RefreshDatabase;

    private const BRANDS_DIR = 'brands/prueba-automatica';

    protected function tearDown(): void
    {
        File::deleteDirectory(public_path(self::BRANDS_DIR));
        if (is_dir(public_path('brands')) && count(File::allFiles(public_path('brands'))) === 0 && count(File::directories(public_path('brands'))) === 0) {
            File::deleteDirectory(public_path('brands'));
        }
        parent::tearDown();
    }

    /** Interpretación vigente mínima para renderizar el PDF clínico. */
    private function makeInterpretation(): Interpretation
    {
        $modality = Modality::create(['name' => 'Radiografía', 'code' => 'RX']);
        $type = StudyType::create(['modality_id' => $modality->id, 'name' => 'Radiografía de tórax PA']);
        $branch = Branch::create(['name' => 'Sucursal Centro']);
        $payer = Payer::create(['name' => 'Público en General']);
        $patient = Patient::create([
            'first_name' => 'Ana', 'paternal_last_name' => 'Prueba', 'birth_date' => '1990-01-01',
            'municipality' => 'BENITO JUAREZ', 'phone_primary' => '5500000000',
        ]);
        $study = Study::create([
            'patient_id' => $patient->id, 'branch_id' => $branch->id,
            'payer_id' => $payer->id, 'study_date' => now(),
        ]);
        $medico = User::create([
            'name' => 'Dra. Prueba', 'email' => 'medico@ejemplo.test', 'password' => 'secret-123',
            'role' => UserRole::MEDICO, 'branch_id' => $branch->id,
        ]);

        return Interpretation::create([
            'study_id' => $study->id, 'study_type_id' => $type->id, 'user_id' => $medico->id,
            'text' => 'Campos pulmonares sin alteraciones.', 'is_current' => true, 'version' => 1, 'status' => 11,
            'approved_at' => now(), 'approved_by' => $medico->id,
        ]);
    }

    /** HTML del PDF clínico tal como lo arma InterpretationPdfService. */
    private function pdfHtml(Interpretation $i): string
    {
        return app(InterpretationPdfService::class)->html($i->study, collect([$i]));
    }

    private function fakeImage(string $name): string
    {
        File::ensureDirectoryExists(public_path(self::BRANDS_DIR));
        // PNG 1×1 transparente.
        File::put(public_path(self::BRANDS_DIR.'/'.$name), base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));

        return self::BRANDS_DIR.'/'.$name;
    }

    public function test_el_nombre_del_centro_sale_de_la_marca_en_login_y_pdf(): void
    {
        config(['brand.clinic_name' => 'Clínica X']);

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Auth/Login')
            ->where('brand.clinic_name', 'Clínica X'));

        $html = $this->pdfHtml($this->makeInterpretation());
        $this->assertStringContainsString('Clínica X', $html);
    }

    public function test_el_ajuste_company_name_manda_sobre_la_marca(): void
    {
        config(['brand.clinic_name' => 'Clínica X']);
        \App\Models\Setting::set('company_name', 'Imagen del Valle');

        $this->assertSame('Imagen del Valle', brand('clinic_name'));
    }

    public function test_producto_y_proveedor_configurables_sin_rastro_de_exclie(): void
    {
        config(['brand.product' => 'Centro Norte RIS', 'brand.vendor' => '', 'brand.tagline' => '']);

        $login = $this->get('/');
        $login->assertOk();
        $this->assertStringNotContainsStringIgnoringCase('exclie', $login->getContent(), 'El HTML del login menciona al producto/proveedor por defecto.');
        $login->assertInertia(fn (Assert $page) => $page
            ->where('brand.product', 'Centro Norte RIS')
            ->where('brand.vendor', '')
            ->where('brand.tagline', 'RIS-PACS'));

        $interpretation = $this->makeInterpretation();
        $html = $this->pdfHtml($interpretation);
        $this->assertStringNotContainsStringIgnoringCase('exclie', $html, 'El PDF de interpretación menciona al producto/proveedor por defecto.');

        // El PDF real (dompdf) también se genera completo con la marca cambiada.
        $pdf = app(InterpretationPdfService::class)->build($interpretation)->output();
        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_con_solo_el_logo_claro_la_barra_lateral_lo_usa(): void
    {
        $light = $this->fakeImage('logo-claro.png');
        config(['brand.logo_path' => $light, 'brand.logo_dark_path' => '']);

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('brand.logo_url', asset($light))
            ->where('brand.logo_dark_url', asset($light)));

        // Impreso clínico (fondo claro): el logotipo claro.
        $this->assertStringContainsString(public_path($light), $this->pdfHtml($this->makeInterpretation()));
    }

    public function test_con_los_dos_logos_cada_fondo_toma_el_suyo(): void
    {
        $light = $this->fakeImage('logo-claro.png');
        $dark = $this->fakeImage('logo-oscuro.png');
        config(['brand.logo_path' => $light, 'brand.logo_dark_path' => $dark]);

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('brand.logo_url', asset($light))
            ->where('brand.logo_dark_url', asset($dark)));

        $html = $this->pdfHtml($this->makeInterpretation());
        $this->assertStringContainsString(public_path($light), $html);
        $this->assertStringNotContainsString(public_path($dark), $html);
    }

    /** SVG mínimo con un hueco (como el símbolo de una marca real): dompdf debe dibujarlo como vector. */
    private function fakeSvg(string $name): string
    {
        File::ensureDirectoryExists(public_path(self::BRANDS_DIR));
        File::put(public_path(self::BRANDS_DIR.'/'.$name), '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 270 100">'
            .'<path fill="#E62329" d="M0 0H270V100H0ZM20 20V80H250V20Z"/></svg>');

        return self::BRANDS_DIR.'/'.$name;
    }

    public function test_el_pdf_clinico_dibuja_un_logotipo_svg_como_vector(): void
    {
        $interpretation = $this->makeInterpretation();
        $service = app(InterpretationPdfService::class);
        $imagenes = fn (string $pdf) => substr_count($pdf, '/Subtype /Image');

        config(['brand.logo_path' => '']);
        $sinLogo = $service->build($interpretation)->output();

        $svg = $this->fakeSvg('logo.svg');
        config(['brand.logo_path' => $svg]);
        $this->assertSame(public_path($svg), Brand::logoFile());
        $conLogo = $service->build($interpretation)->output();

        $this->assertStringStartsWith('%PDF', $conLogo);
        // Mismas imágenes que sin logotipo: el SVG entra como trazos (nítido a cualquier escala).
        $this->assertSame($imagenes($sinLogo), $imagenes($conLogo));
        $this->assertStringContainsString(public_path($svg), $this->pdfHtml($interpretation));
    }

    public function test_correos_y_barra_colapsada_toman_sus_propios_logos(): void
    {
        $svg = $this->fakeSvg('logo.svg');
        $png = $this->fakeImage('logo-correo.png');
        $mark = $this->fakeSvg('marca.svg');
        config(['brand.logo_path' => $svg, 'brand.logo_email_path' => $png, 'brand.logo_mark_path' => $mark]);

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('brand.logo_url', asset($svg))
            ->where('brand.logo_email_url', asset($png))
            ->where('brand.logo_mark_url', asset($mark)));

        // Gmail y Outlook no muestran SVG: el correo lleva el PNG.
        $patient = Patient::create([
            'first_name' => 'Ana', 'paternal_last_name' => 'Prueba', 'birth_date' => '1990-01-01',
            'municipality' => 'BENITO JUAREZ', 'phone_primary' => '5500000000',
        ]);
        $html = (new \App\Mail\PortalAccessLinkMail($patient, 'https://resultados.ejemplo.test/r/x', now()->addDay()))->render();
        $this->assertStringContainsString(asset($png), $html);
        $this->assertStringNotContainsString(asset($svg), $html);
    }

    public function test_sin_logos_propios_el_correo_usa_el_claro_y_no_hay_marca_compacta(): void
    {
        $svg = $this->fakeSvg('logo.svg');
        config(['brand.logo_path' => $svg, 'brand.logo_email_path' => '', 'brand.logo_mark_path' => '']);

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('brand.logo_email_url', asset($svg))
            ->where('brand.logo_mark_url', null));
    }

    public function test_sin_logos_se_usa_el_logotipo_tipografico(): void
    {
        config(['brand.logo_path' => '', 'brand.logo_dark_path' => '']);

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('brand.logo_url', null)
            ->where('brand.logo_dark_url', null));
        $this->assertStringStartsWith('data:image/svg+xml;base64,', Brand::get('favicon_url'));
    }

    public function test_los_colores_se_validan_y_el_texto_queda_legible(): void
    {
        // Primario oscuro → texto blanco; primario claro → texto slate-900.
        $this->assertSame('#ffffff', Brand::foregroundOn('#0d9488'));
        $this->assertSame('#0f172a', Brand::foregroundOn('#fde047'));

        // Barra lateral clara → se oscurece hasta que el texto del menú (slate-300) alcance AA.
        config(['brand.color_nav' => '#e2e8f0', 'brand.color_primary' => 'no-es-un-color', 'brand.color_accent' => '#abc']);
        $b = Brand::all();
        $this->assertGreaterThanOrEqual(4.5, Brand::contrast('#cbd5e1', $b['color_nav']));
        $this->assertSame(Brand::FALLBACK_PRIMARY, $b['color_primary'], 'Un color inválido cae al respaldo.');
        $this->assertSame('#aabbcc', $b['color_accent']);

        $css = Brand::cssDeclarations();
        foreach (['--primary-token', '--primary-foreground', '--nav', '--accent-brand'] as $var) {
            $this->assertStringContainsString($var.':', $css);
        }
        $this->get('/')->assertSee('--accent-brand:#aabbcc', false);
    }
}

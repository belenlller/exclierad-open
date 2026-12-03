<?php

namespace App\Console\Commands;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Http\Controllers\BiopsyDocumentController;
use App\Http\Controllers\CorteController;
use App\Http\Controllers\DocenciaController;
use App\Http\Controllers\HemodialysisNoteController;
use App\Http\Controllers\LoyaltyCardController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\StudyResultLinkController;
use App\Mail\InterpretationResultMail;
use App\Mail\PortalAccessLinkMail;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\HemodialysisNote;
use App\Models\Interpretation;
use App\Models\Modality;
use App\Models\PathologyShipment;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\ResidentProfile;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use App\Services\BiopsyResultPdfService;
use App\Services\InterpretationPdfService;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Genera una MUESTRA de cada impreso del sistema con datos 100 % ficticios, para revisar el diseño
 * (membrete, pie sanitario, QR, paginado) sin tocar ninguna base real.
 *
 *  - Base propia: `database/impresos-<empresa>.sqlite` (ignorada por git), sembrada con los seeders de
 *    demostración; encima se crean los casos que cada impreso necesita.
 *  - Marca: un archivo `BRAND_*` (el de la instancia) y la carpeta de sus logotipos, que se copian a
 *    `public/brands/...` (también ignorada). Sin archivo, la marca de ejemplo del `.env` local.
 *  - Salida: `<salida>/<impreso>-<empresa>.pdf` y el PNG de la primera hoja (`pdftoppm`). Los impresos
 *    que se imprimen desde el navegador (nota de venta, corte, ficha, tarjeta y correos) se pasan a PDF
 *    con Chrome sin ventana cuando está instalado; si no, quedan como HTML.
 *
 * Solo corre fuera de producción.
 */
class ImpresosMuestras extends Command
{
    protected $signature = 'impresos:muestras
        {--empresa=demo : Nombre corto de la instancia (el slug de su paquete de marca); nombra la base y los archivos}
        {--marca= : Archivo BRAND_* de la instancia (p. ej. el marca-<instancia>.env de su paquete)}
        {--paquete= : Carpeta del paquete de marca (por omisión BRAND_PACKAGE_DIR): de su sedes-iniciales.php sale la sede secundaria con ficha}
        {--logos= : Carpeta con los logotipos que el archivo de marca referencia (se copia a public/brands/<carpeta>)}
        {--salida= : Carpeta de salida (por omisión ../pruebas/impresos)}
        {--portal= : URL pública del portal de resultados para los QR (por omisión la configurada)}
        {--hemodialisis : Enciende FEATURE_HEMODIALISIS (instancia de hemodiálisis)}
        {--sin-sembrar : Reutiliza la base de la corrida anterior}
        {--chrome=/Applications/Google Chrome.app/Contents/MacOS/Google Chrome : Ejecutable de Chrome para los impresos HTML}';

    protected $description = 'Genera muestras PDF/PNG de todos los impresos con datos ficticios (revisión de diseño)';

    /** Variable BRAND_* → clave de config/brand.php. */
    private const BRAND_KEYS = [
        'BRAND_PRODUCT' => 'product', 'BRAND_TAGLINE' => 'tagline', 'BRAND_VENDOR' => 'vendor',
        'BRAND_CLINIC_NAME' => 'clinic_name', 'BRAND_CLINIC_SHORT' => 'clinic_short',
        'BRAND_LOGO' => 'logo_path', 'BRAND_LOGO_DARK' => 'logo_dark_path', 'BRAND_LOGO_EMAIL' => 'logo_email_path',
        'BRAND_LOGO_MARK' => 'logo_mark_path', 'BRAND_FAVICON' => 'favicon_path',
        'BRAND_COLOR_PRIMARY' => 'color_primary', 'BRAND_COLOR_NAV' => 'color_nav', 'BRAND_COLOR_ACCENT' => 'color_accent',
        'BRAND_LEGAL_FOOTER' => 'legal_footer', 'BRAND_TAX_ID' => 'tax_id', 'BRAND_CONTACT_PHONE' => 'contact_phone',
        'BRAND_CONTACT_EMAIL' => 'contact_email', 'BRAND_ADDRESS' => 'address', 'BRAND_LEGAL_NAME' => 'legal_name',
        'BRAND_SCHEDULE' => 'schedule', 'BRAND_WEBSITE' => 'website', 'BRAND_DOCUMENT_PLACE' => 'document_place',
        'BRAND_LICENCIA_SANITARIA' => 'sanitary_license', 'BRAND_RESPONSABLE_SANITARIO' => 'sanitary_responsible',
        'BRAND_RESPONSABLE_SANITARIO_ESPECIALIDAD' => 'sanitary_responsible_specialty',
        'BRAND_RESPONSABLE_SANITARIO_CEDULA' => 'sanitary_responsible_license',
        'BRAND_RESPONSABLE_SANITARIO_CEDULA_ESPECIALIDAD' => 'sanitary_responsible_specialty_license',
        'BRAND_PRIVACY_NOTICE' => 'privacy_notice', 'BRAND_PRIVACY_URL' => 'privacy_url',
        'BRAND_DEFAULT_STATE' => 'default_state', 'BRAND_DEFAULT_MUNICIPALITY' => 'default_municipality',
    ];

    private string $empresa;

    /** Sede secundaria del paquete de marca (con su ficha y logotipo), si la hay. */
    private ?Branch $secondary = null;

    private string $out;

    private User $admin;

    private User $radiologo;

    private array $generated = [];

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('Este comando genera datos ficticios y no corre en producción.');

            return self::FAILURE;
        }

        $this->empresa = Str::slug((string) $this->option('empresa')) ?: 'demo';
        $this->out = rtrim((string) ($this->option('salida') ?: base_path('../pruebas/impresos')), '/');
        File::ensureDirectoryExists($this->out);
        $this->out = realpath($this->out) ?: $this->out; // Chrome exige rutas absolutas en file://

        $this->applyBrand();
        $this->useSampleDatabase();
        $this->fixtures();

        Auth::login($this->admin);
        $this->interpretaciones();
        $this->caja();
        $this->convenio();
        $this->biopsias();
        $this->hemodialisis();
        $this->fichaYTarjeta();
        $this->cuadroDeHonor();
        $this->correos();

        $this->newLine();
        $this->table(['Impreso', 'Archivo'], array_map(fn ($n, $f) => [$n, $f], array_keys($this->generated), $this->generated));

        return self::SUCCESS;
    }

    // ── Preparación ────────────────────────────────────────────────────────────────────────────

    private function applyBrand(): void
    {
        if ($this->option('hemodialisis')) {
            config(['features.hemodialisis' => true]);
        }
        if ($portal = $this->option('portal')) {
            config(['portal.url' => rtrim($portal, '/'), 'portal.host' => parse_url($portal, PHP_URL_HOST)]);
        }
        $file = $this->option('marca');
        if (! $file) {
            return;
        }
        if (! is_file($file)) {
            $this->warn("No existe el archivo de marca {$file}; se usa la marca local.");

            return;
        }
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if (! preg_match('/^([A-Z_]+)=(.*)$/', trim($line), $m)) {
                continue;
            }
            $value = trim($m[2]);
            if (strlen($value) >= 2 && $value[0] === '"' && str_ends_with($value, '"')) {
                $value = substr($value, 1, -1);
            }
            if (isset(self::BRAND_KEYS[$m[1]])) {
                config(['brand.'.self::BRAND_KEYS[$m[1]] => $value]);
            }
        }
        // Logotipos: a la carpeta pública que referencia BRAND_LOGO (p. ej. public/brands/<instancia>).
        $logos = $this->option('logos');
        $target = dirname((string) config('brand.logo_path', ''));
        if ($logos && is_dir($logos) && $target !== '' && $target !== '.') {
            File::copyDirectory($logos, public_path($target));
        }
    }

    private function useSampleDatabase(): void
    {
        $path = database_path("impresos-{$this->empresa}.sqlite");
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $path]);
        DB::purge('sqlite');
        if (! $this->option('sin-sembrar')) {
            File::delete($path);
            touch($path);
            $this->info('Sembrando la base de muestra (demo ficticio)…');
            $this->callSilently('migrate:fresh', ['--seed' => true, '--force' => true]);
        }
        Storage::fake('public'); // firmas y logotipos de emisor: nunca en el disco real
    }

    /** Casos que los seeders no dejan listos: radiólogo con cédulas y firma, médico que envía, sede secundaria. */
    private function fixtures(): void
    {
        $this->admin = User::where('role', UserRole::ADMIN)->orderBy('id')->firstOrFail();
        $this->radiologo = User::where('role', UserRole::MEDICO)->orderBy('id')->firstOrFail();
        $this->radiologo->forceFill([
            'name' => 'Dra. Radióloga Ficticia',
            'specialty' => 'Radiología e Imagen',
            'professional_id' => '0000001',
            'specialty_professional_id' => '0000002',
            'signature_path' => $this->signatureImage(),
        ])->save();

        Doctor::firstOrCreate(['name' => 'Dr. Referente Ficticio'], ['active' => true, 'specialty' => 'Medicina Interna']);

        $main = Branch::where('is_main', true)->first() ?? Branch::orderBy('id')->firstOrFail();
        $main->update(['is_main' => true, 'code' => $main->code ?: 'MAT']);

        // Sede secundaria con su ficha pública y su logotipo: la primera sección «create» del
        // sedes-iniciales.php del paquete de marca (si la instancia tiene paquete).
        if ($branch = $this->secondaryBranch()) {
            $this->secondary = Branch::updateOrCreate(['code' => $branch['code']], $branch + ['schedule_text' => 'Lunes a viernes 7:00–19:00 · Sábado 8:00–14:00']);
        }
    }

    /** @return array<string, mixed>|null ficha de la sede secundaria del paquete de marca */
    private function secondaryBranch(): ?array
    {
        $dir = rtrim((string) ($this->option('paquete') ?: config('brand.package_dir', '')), '/');
        $file = $dir === '' ? '' : "{$dir}/sedes-iniciales.php";
        $sedes = $file !== '' && is_file($file) ? require $file : [];
        foreach (is_array($sedes) ? $sedes : [] as $key => $section) {
            if ($key !== 'matriz' && ($section['create'] ?? false) && isset($section['branch']['code'])) {
                return $section['branch'];
            }
        }

        return null;
    }

    /** Firma manuscrita ficticia (PNG transparente con GD). */
    private function signatureImage(): string
    {
        $img = imagecreatetruecolor(420, 140);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
        $ink = imagecolorallocate($img, 25, 35, 60);
        imagesetthickness($img, 3);
        $prev = null;
        for ($x = 20; $x <= 400; $x += 4) {
            $t = ($x - 20) / 380;
            $y = 70 + 38 * sin($t * 14) * (1 - $t * 0.6) + 18 * sin($t * 3.3);
            if ($prev) {
                imageline($img, $prev[0], (int) $prev[1], $x, (int) $y, $ink);
            }
            $prev = [$x, $y];
        }
        ob_start();
        imagepng($img);
        $png = ob_get_clean();
        Storage::disk('public')->put('firmas/muestra.png', $png);

        return 'firmas/muestra.png';
    }

    // ── Impresos ───────────────────────────────────────────────────────────────────────────────

    private function interpretaciones(): void
    {
        $main = Branch::where('is_main', true)->firstOrFail();
        $study = $this->studyWithReports($main, [
            ['Tomografía de cráneo simple', 'TC', $this->reportHtml('cráneo')],
            ['Radiografía de tórax PA y lateral', 'RX', $this->reportHtml('tórax')],
        ]);
        $service = app(InterpretationPdfService::class);
        $reports = $service->currentFor($study);
        $this->save('interpretacion', $service->buildForStudy($study, $reports)->output());
        $this->save('interpretacion-carta-medico', $service->buildForStudy($study, $reports, toDoctor: true)->output());

        if ($this->secondary) {
            $study = $this->studyWithReports($this->secondary, [['Resonancia magnética de rodilla', 'RM', $this->reportHtml('rodilla')]]);
            $this->save('interpretacion-sede-secundaria', $service->buildForStudy($study, $service->currentFor($study))->output());
        }
    }

    private function studyWithReports(Branch $branch, array $services): Study
    {
        $patient = Patient::create([
            'first_name' => 'Paciente', 'paternal_last_name' => 'Ficticio', 'maternal_last_name' => 'de Muestra',
            'gender' => 'F', 'birth_date' => '1980-03-15', 'municipality' => brand('default_municipality') ?: 'NO ESPECIFICADO',
            'phone_primary' => '5500000000', 'email' => 'paciente.muestra@ejemplo.test',
        ]);
        $study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => Payer::orderBy('id')->value('id'),
            'doctor_id' => Doctor::where('name', 'Dr. Referente Ficticio')->value('id'),
            'technician_id' => User::where('role', UserRole::TECNICO)->value('id'),
            'radiologist_id' => $this->radiologo->id,
            'study_date' => now()->subDays(2)->setTime(10, 20),
            'status' => StudyStatus::APROBADO,
        ]);
        foreach ($services as [$name, $code, $html]) {
            $modality = Modality::firstOrCreate(['code' => $code], ['name' => $code]);
            $type = StudyType::firstOrCreate(['name' => $name, 'modality_id' => $modality->id], ['is_interpretable' => true, 'active' => true]);
            $study->studyTypes()->attach($type->id);
            Interpretation::create([
                'study_id' => $study->id, 'study_type_id' => $type->id, 'user_id' => $this->radiologo->id,
                'text' => $html, 'is_current' => true, 'version' => 1, 'kind' => 'oficial',
                'status' => StudyStatus::APROBADO->value, 'approved_at' => now()->subDay()->setTime(13, 5), 'approved_by' => $this->radiologo->id,
            ]);
        }

        return $study->fresh();
    }

    private function reportHtml(string $region): string
    {
        return '<p><strong>Motivo del estudio:</strong> valoración de '.$region.' por dolor de dos semanas de evolución (dato ficticio de muestra).</p>'
            .'<p><strong>Técnica:</strong> adquisición estándar del protocolo institucional, sin medio de contraste.</p>'
            .'<p><strong>Hallazgos:</strong> estructuras óseas de morfología y densidad conservadas. No se identifican lesiones focales, '
            .'colecciones ni alteraciones de los tejidos blandos. Relaciones anatómicas respetadas. El resto de las estructuras '
            .'valoradas no muestra alteraciones en este estudio.</p>'
            .'<p><strong>Conclusión:</strong></p><ul><li>Estudio sin alteraciones significativas.</li><li>Se sugiere correlación clínica.</li></ul>'
            .'<p><em>Documento de muestra con datos ficticios; no corresponde a ningún paciente.</em></p>';
    }

    private function caja(): void
    {
        $payment = Payment::whereNull('cancelled_at')->where('is_drill', false)->whereHas('tenders')->latest('id')->first()
            ?? Payment::latest('id')->first();
        if (! $payment) {
            $this->warn('Sin cobros sembrados: no hay nota de venta ni corte.');

            return;
        }
        $html = $this->invoke(PaymentController::class, 'receipt', ['id' => $payment->id])->render();
        $this->saveHtml('nota-venta', $html);

        $date = $payment->created_at->toDateString();
        $request = Request::create('/corte/hoja', 'GET', ['fecha' => $date, 'usuario' => $payment->collected_by]);
        $html = $this->invoke(CorteController::class, 'sheet', ['request' => $this->asAdmin($request)])->render();
        $this->saveHtml('corte-hoja', $html, landscape: true);
    }

    private function convenio(): void
    {
        $request = $this->asAdmin(Request::create('/reports/convenio/pdf', 'GET', ['mes' => now()->format('Y-m'), 'vista' => 'por_cobrar']));
        $this->save('reporte-convenio', $this->invoke(ReportController::class, 'convenioPdf', ['request' => $request])->getContent());
    }

    private function biopsias(): void
    {
        $service = app(BiopsyResultPdfService::class);
        $ready = $service->readyStudyIds(Study::interventional()->pluck('id')->all());
        $study = $ready ? Study::find(max($ready)) : null;
        if (! $study) {
            $this->warn('Sin biopsia lista (nota finalizada + correlación firmada): no hay impresos de biopsia.');

            return;
        }
        $request = $this->asAdmin(Request::create('/biopsias', 'GET'));
        $this->save('biopsia-nota-procedimiento', $this->invoke(BiopsyDocumentController::class, 'notePdf', ['request' => $request, 'study' => $study])->getContent());
        $this->save('biopsia-resultado', $service->build($study)->output());
        $this->save('biopsia-etiquetas', $this->invoke(BiopsyDocumentController::class, 'labelsPdf', ['request' => $request, 'study' => $study])->getContent());
        if ($shipment = PathologyShipment::whereHas('procedure', fn ($q) => $q->where('study_id', $study->id))->first()) {
            $this->save('patologia-hoja-envio', $this->invoke(BiopsyDocumentController::class, 'shipmentPdf', ['request' => $request, 'shipment' => $shipment])->getContent());
        }
    }

    private function hemodialisis(): void
    {
        if (! config('features.hemodialisis')) {
            return;
        }
        $note = HemodialysisNote::whereNotNull('physician_signed_at')->where('is_current', true)->latest('id')->first();
        if (! $note) {
            $this->warn('Sin nota de hemodiálisis cerrada: no hay hoja de sesión.');

            return;
        }
        $request = $this->asAdmin(Request::create('/hemodialisis', 'GET'));
        $this->save('hemodialisis-nota-medica', $this->invoke(HemodialysisNoteController::class, 'pdf', ['request' => $request, 'study' => $note->study])->getContent());
    }

    private function fichaYTarjeta(): void
    {
        $study = Study::whereHas('interpretations', fn ($q) => $q->where('status', StudyStatus::APROBADO->value))->latest('id')->firstOrFail();
        $request = $this->asAdmin(Request::create("/studies/{$study->id}/links/ficha", 'POST'));
        $this->saveHtml('ficha-acceso-portal', $this->invoke(StudyResultLinkController::class, 'ficha', ['request' => $request, 'study' => $study])->getContent());

        $request = $this->asAdmin(Request::create('/tarjetas', 'GET'));
        $html = $this->invoke(LoyaltyCardController::class, 'print', ['request' => $request, 'patient' => $study->patient])->render();
        $this->saveHtml('tarjeta-cliente-frecuente', $html, paper: '85.6mm 53.98mm');
    }

    private function cuadroDeHonor(): void
    {
        $profile = ResidentProfile::first();
        if (! $profile) {
            return;
        }
        $request = $this->asAdmin(Request::create('/docencia', 'GET'));
        $this->save('cuadro-de-honor', $this->invoke(DocenciaController::class, 'honorRoll', ['request' => $request, 'userId' => $profile->user_id])->getContent());
    }

    private function correos(): void
    {
        $interpretation = Interpretation::where('status', StudyStatus::APROBADO->value)->where('is_current', true)->latest('id')->firstOrFail();
        $url = rtrim((string) (config('portal.url') ?: config('app.url')), '/').'/resultados/t/ENLACE-FICTICIO-DE-MUESTRA';
        $this->saveHtml('correo-resultados', (new InterpretationResultMail($interpretation, $url))->render());
        $this->saveHtml('correo-enlace-acceso', (new PortalAccessLinkMail($interpretation->study->patient, $url, now()->addDays(7)))->render());
    }

    // ── Utilidades ─────────────────────────────────────────────────────────────────────────────

    private function asAdmin(Request $request): Request
    {
        $request->setUserResolver(fn () => $this->admin);

        return $request;
    }

    private function invoke(string $controller, string $method, array $parameters): mixed
    {
        return app()->call([app($controller), $method], $parameters);
    }

    private function save(string $name, string $pdf): void
    {
        $file = "{$this->out}/{$name}-{$this->empresa}.pdf";
        file_put_contents($file, $pdf);
        $this->png($file);
        $this->generated[$name] = basename($file);
        $this->line("  ✓ {$name}");
    }

    /** HTML del navegador → PDF con Chrome sin ventana (las URL de public/ se vuelven archivos locales). */
    private function saveHtml(string $name, string $html, bool $landscape = false, ?string $paper = null): void
    {
        $base = "{$this->out}/{$name}-{$this->empresa}";
        $public = $this->fileUrl(public_path());
        $html = str_replace([rtrim((string) config('app.url'), '/').'/', 'http://localhost/'], $public.'/', $html);
        if ($landscape || $paper) {
            $size = $paper ?? 'letter landscape';
            $html = preg_replace('/<\/head>/i', "<style>@page { size: {$size}; }</style></head>", $html, 1);
        }
        file_put_contents("{$base}.html", $html);

        $chrome = (string) $this->option('chrome');
        if (! is_file($chrome)) {
            $this->generated[$name] = basename("{$base}.html").' (sin Chrome: no se convirtió a PDF)';

            return;
        }
        $process = new Process([$chrome, '--headless=new', '--disable-gpu', '--no-pdf-header-footer', '--print-to-pdf='.$base.'.pdf',
            '--run-all-compositor-stages-before-draw', '--virtual-time-budget=2000', $this->fileUrl("{$base}.html")]);
        $process->setTimeout(60)->run();
        if (! is_file("{$base}.pdf")) {
            $this->warn("Chrome no generó {$name}: ".trim($process->getErrorOutput()));

            return;
        }
        File::delete("{$base}.html");
        $this->png("{$base}.pdf");
        $this->generated[$name] = basename("{$base}.pdf");
        $this->line("  ✓ {$name}");
    }

    /** URL file:// válida aunque la ruta tenga espacios. */
    private function fileUrl(string $path): string
    {
        return 'file://'.implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    private function png(string $pdf): void
    {
        $prefix = substr($pdf, 0, -4);
        $process = new Process(['pdftoppm', '-png', '-r', '80', '-f', '1', '-l', '1', '-singlefile', $pdf, $prefix]);
        $process->run();
    }
}

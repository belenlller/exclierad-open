<?php

namespace Tests\Feature\Seguridad;

use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\Services\AnthropicClient;
use App\Domain\Ai\Services\GeminiClient;
use App\Domain\Ai\Services\GoogleCloudToken;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Services\FacturapiClient;
use App\Domain\Billing\Services\InvoiceService;
use App\Domain\Clinical\Services\MedGemmaService;
use App\Models\Emisor;
use App\Models\Invoice;
use App\Models\PatientUser;
use App\Models\PatientUserChannel;
use App\Models\StudyImage;
use Database\Seeders\AiModelsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\TestCase;

/**
 * Revisión de seguridad del 23-nov, hallazgo 4: el registro de errores guardaba el cuerpo de las respuestas de
 * terceros. Facturapi repite el RFC y el nombre del receptor; la IA repite lo que se le mandó (texto clínico); el
 * servidor de correo repite el destinatario. Ahora el registro guarda código de estado, tipo de error y longitud
 * (App\Support\ThirdPartyLog), nunca el cuerpo. Lo que ve el usuario no cambia. Datos ficticios.
 */
class RegistrosSinTextoDeTercerosTest extends TestCase
{
    use BuildsPortalFixtures;
    use RefreshDatabase;

    /** RFC genérico de extranjero del SAT y un nombre inventado: lo que Facturapi repetiría. */
    private const RFC = 'XEXX010101000';

    private const NOMBRE = 'PERSONA FICTICIA DE PRUEBA';

    /** Texto «clínico» que el proveedor de IA repetiría en su error. */
    private const CLINICO = 'NODULO-FICTICIO-7781';

    private const CORREO = 'destinatario@ficticio.test';

    /** @var list<array{level: string, message: string, context: array}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalFixtures();
        Http::preventStrayRequests();
        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logged[] = ['level' => $e->level, 'message' => $e->message, 'context' => $e->context];
        });
    }

    private function assertLogWithout(string ...$needles): void
    {
        $text = (string) json_encode($this->logged, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        foreach ($needles as $needle) {
            $this->assertStringNotContainsString($needle, $text, "El registro guarda «{$needle}».");
        }
    }

    private function contextOf(string $message): array
    {
        $entry = collect($this->logged)->firstWhere('message', $message);
        $this->assertNotNull($entry, "No se registró «{$message}».");

        return $entry['context'];
    }

    // ── Facturapi ────────────────────────────────────────────────────────────────────────────────

    private function facturapiFails(int $status): void
    {
        config(['services.facturapi.base_url' => 'https://facturapi.prueba/v2', 'services.facturapi.api_key' => 'clave-de-prueba']);
        Http::fake(['facturapi.prueba/*' => Http::response([
            'message' => 'El RFC '.self::RFC.' no corresponde a '.self::NOMBRE, 'path' => 'customer.tax_id', 'status' => $status,
        ], $status)]);
    }

    public function test_facturapi_registra_estado_y_longitud_sin_el_rfc_ni_el_nombre(): void
    {
        $this->facturapiFails(400);

        try {
            app(FacturapiClient::class)->createCustomer(['legal_name' => self::NOMBRE, 'tax_id' => self::RFC]);
            $this->fail('Se esperaba BillingException.');
        } catch (BillingException) {
        }

        $this->assertLogWithout(self::RFC, self::NOMBRE);
        $ctx = $this->contextOf('FacturapiClient: createCustomer falló');
        $this->assertSame(400, $ctx['status']);
        $this->assertGreaterThan(0, $ctx['length']);
    }

    public function test_la_descarga_fallida_del_cfdi_no_repite_el_mensaje_del_proveedor(): void
    {
        $this->facturapiFails(404);
        $invoice = (new Invoice)->forceFill(['id' => 77, 'facturapi_invoice_id' => 'inv_ficticia', 'uuid' => 'UUID-FICTICIO']);

        // storeArtifacts es privado: es el paso que descarga XML y PDF tras timbrar y registra si falla.
        (new \ReflectionMethod(InvoiceService::class, 'storeArtifacts'))->invoke(app(InvoiceService::class), $invoice, new Emisor);

        $this->assertLogWithout(self::RFC, self::NOMBRE);
        $ctx = $this->contextOf('CFDI: no se pudieron guardar XML/PDF');
        $this->assertSame('BillingException', $ctx['error_type']);
    }

    // ── Claude y Gemini ──────────────────────────────────────────────────────────────────────────

    public function test_claude_y_gemini_registran_el_tipo_de_error_sin_el_cuerpo(): void
    {
        config([
            'services.anthropic.use_vertex' => false,
            'services.anthropic.api_key' => 'clave-de-prueba',
            'services.anthropic.base_url' => 'https://anthropic.prueba/v1',
            'services.gemini.api_key' => 'clave-de-prueba',
            'services.gemini.base_url' => 'https://gemini.prueba/v1beta',
        ]);
        Http::fake([
            'anthropic.prueba/*' => Http::response(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'Texto recibido: '.self::CLINICO]], 400),
            'gemini.prueba/*' => Http::response(['error' => ['code' => 400, 'message' => 'Entrada: '.self::CLINICO, 'status' => 'INVALID_ARGUMENT']], 400),
        ]);
        $tool = ['name' => 'registrar', 'description' => 'Estructura.', 'input_schema' => ['type' => 'object', 'properties' => []]];

        try {
            (new AnthropicClient)->structured('modelo-de-prueba', 'Dictado: '.self::CLINICO, $tool, 'Sistema de prueba.');
            $this->fail('Se esperaba AiProviderException.');
        } catch (AiProviderException) {
        }
        try {
            (new GeminiClient)->generateContent('modelo-de-prueba', [['text' => 'Dictado: '.self::CLINICO]]);
            $this->fail('Se esperaba AiProviderException.');
        } catch (AiProviderException) {
        }

        $this->assertLogWithout(self::CLINICO);
        $claude = $this->contextOf('AnthropicClient: respuesta no exitosa');
        $this->assertSame([400, 'invalid_request_error'], [$claude['status'], $claude['error_type']]);
        $gemini = $this->contextOf('GeminiClient: respuesta no exitosa');
        $this->assertSame([400, 'INVALID_ARGUMENT'], [$gemini['status'], $gemini['error_type']]);
    }

    // ── MedGemma (Vertex) ────────────────────────────────────────────────────────────────────────

    private ?string $keyFile = null;

    protected function tearDown(): void
    {
        if ($this->keyFile !== null && is_file($this->keyFile)) {
            unlink($this->keyFile);
        }
        parent::tearDown();
    }

    /** @var array{0: array, 1: int} lo que responde el Vertex simulado */
    private array $vertex = [[], 200];

    /**
     * Vertex con una llave de cuenta de servicio de mentira, generada en el momento. Http::fake se registra una
     * sola vez (el primer stub que coincide gana) y responde lo que diga $this->vertex.
     */
    private function vertexAnswers(array $body, int $status): void
    {
        $this->vertex = [$body, $status];
        if ($this->keyFile !== null) {
            return;
        }
        Cache::forget(GoogleCloudToken::CACHE_KEY);
        $pkey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($pkey, $pem);
        $this->keyFile = tempnam(sys_get_temp_dir(), 'sa-test-');
        file_put_contents($this->keyFile, json_encode([
            'type' => 'service_account', 'private_key' => $pem,
            'client_email' => 'vertex-prueba@proyecto-prueba.iam.gserviceaccount.com', 'token_uri' => 'https://oauth2.googleapis.com/token',
        ]));
        config([
            'services.google_cloud.credentials' => $this->keyFile,
            'services.medgemma' => ['project_id' => 'proyecto-prueba', 'location' => 'us-central1', 'endpoint_id' => 'mg-prueba', 'dedicated_dns' => 'mg-prueba.prediction.vertexai.goog'],
        ]);
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'tok-sa', 'expires_in' => 3600]),
            'mg-prueba.prediction.vertexai.goog/*' => fn () => Http::response($this->vertex[0], $this->vertex[1]),
        ]);
    }

    private function image(): StudyImage
    {
        $this->seed(AiModelsSeeder::class);
        Storage::fake('local');
        Storage::disk('local')->put('dicom/prueba/corte-0.png', 'png-ficticio');

        return StudyImage::create([
            'study_id' => $this->study($this->patient())->id, 'status' => 'ready', 'disk' => 'local', 'modality' => 'MG',
            'png_paths' => ['dicom/prueba/corte-0.png'], 'image_count' => 1,
        ]);
    }

    public function test_medgemma_no_guarda_el_cuerpo_ni_en_el_registro_ni_en_el_error_que_se_registra(): void
    {
        // Pre-calentamiento rechazado.
        $this->vertexAnswers(['error' => ['code' => 403, 'message' => 'Rechazado: '.self::CLINICO, 'status' => 'PERMISSION_DENIED']], 403);
        app(MedGemmaService::class)->warmUp();
        $this->assertLogWithout(self::CLINICO);
        $ctx = $this->contextOf('Apoyo IA: el endpoint de MedGemma rechazó el pre-calentamiento');
        $this->assertSame([403, 'PERMISSION_DENIED'], [$ctx['status'], $ctx['error_type']]);

        // Análisis con error: el mensaje de la excepción es el que InterpretationAiController registra.
        $this->vertexAnswers(['error' => ['code' => 400, 'message' => 'Entrada inválida: '.self::CLINICO, 'status' => 'INVALID_ARGUMENT']], 400);
        $image = $this->image();
        try {
            app(MedGemmaService::class)->generateReport($image, 'Mastografía de prueba', 'Antecedente: '.self::CLINICO);
            $this->fail('Se esperaba RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString(self::CLINICO, $e->getMessage());
            $this->assertStringContainsString('400', $e->getMessage());
        }

        // Respuesta sin texto que leer.
        $this->vertexAnswers(['predictions' => ['choices' => [['message' => ['content' => '']]]], 'nota' => self::CLINICO], 200);
        try {
            app(MedGemmaService::class)->generateReport($image, 'Mastografía de prueba');
            $this->fail('Se esperaba RuntimeException.');
        } catch (\RuntimeException) {
        }
        $this->assertLogWithout(self::CLINICO);
        $this->assertGreaterThan(0, $this->contextOf('MedGemma respuesta sin texto parseable')['length']);
    }

    // ── Correo al paciente ───────────────────────────────────────────────────────────────────────

    private function smtpRejects(string $method): void
    {
        Mail::shouldReceive($method)->andThrow(new TransportException(
            'Expected response code "250" but got code "550", with message "550 5.1.1 <'.self::CORREO.'>: Recipient address rejected".', 550,
        ));
    }

    public function test_el_rechazo_del_servidor_de_correo_no_deja_el_destinatario_en_el_registro(): void
    {
        $this->study($this->patient(['email' => self::CORREO]));
        $this->smtpRejects('to');
        $this->post('/resultados/solicitar-enlace', ['email' => self::CORREO])->assertRedirect(route('results.portal'));

        $account = PatientUser::create(['name' => 'Cuenta ficticia', 'password' => 'clave-ficticia-1']);
        PatientUserChannel::create(['patient_user_id' => $account->id, 'type' => 'email', 'value' => self::CORREO, 'verified_at' => now(), 'is_primary' => true]);
        $this->smtpRejects('raw');
        $this->post('/portal/login/code', ['email' => self::CORREO])->assertRedirect();

        $this->assertLogWithout(self::CORREO);
        $ctx = $this->contextOf('Fallo al enviar magic-link del portal de resultados');
        $this->assertSame(['TransportException', 550], [$ctx['error_type'], $ctx['code']]);
        $this->assertSame('TransportException', $this->contextOf('Fallo al enviar OTP del portal')['error_type']);
    }
}

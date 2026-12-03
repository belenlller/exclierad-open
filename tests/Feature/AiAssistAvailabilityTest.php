<?php

namespace Tests\Feature;

use App\Domain\Ai\Services\AiCreditService;
use App\Domain\Ai\Services\GoogleCloudToken;
use App\Domain\Clinical\Services\MedGemmaService;
use App\Enums\UserRole;
use App\Models\Study;
use App\Models\StudyAiAnalysis;
use App\Models\StudyImage;
use App\Models\User;
use Database\Seeders\AiModelsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Apoyo IA (MedGemma en Vertex) fuera de Cloud Run: el pre-calentamiento dice si el modelo se puede
 * usar, un análisis fallido termina con un mensaje llano y ninguna respuesta lleva detalles internos
 * (Vertex, cuenta de servicio, rutas). Vertex, Google y el disco están simulados; datos ficticios.
 */
class AiAssistAvailabilityTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    private const ENDPOINT = 'mg-prueba.prediction.vertexai.goog/*';

    private const TOKEN_URI = 'https://oauth2.googleapis.com/token';

    /** Palabras que nunca deben llegar al navegador. */
    private const INTERNAL = ['Vertex', 'cuenta de servicio', 'GOOGLE_VERTEX', 'metadata', 'Cloud Run', '.json', '/private/', 'oauth2'];

    private ?string $keyFile = null;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::forget(GoogleCloudToken::CACHE_KEY);
        config([
            'services.google_cloud.credentials' => null,
            'services.medgemma' => [
                'project_id' => 'proyecto-prueba',
                'location' => 'us-central1',
                'endpoint_id' => 'mg-prueba',
                'dedicated_dns' => 'mg-prueba.prediction.vertexai.goog',
            ],
        ]);
        // Cualquier petición que no esté simulada revienta la prueba: nunca se llama a la IA real.
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        if ($this->keyFile !== null && is_file($this->keyFile)) {
            unlink($this->keyFile);
        }
        parent::tearDown();
    }

    /** Llave de cuenta de servicio de mentira, generada en el momento (nada de secretos en el repo). */
    private function useFakeServiceAccountKey(): void
    {
        $pkey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($pkey, $pem);
        $this->keyFile = tempnam(sys_get_temp_dir(), 'sa-test-');
        file_put_contents($this->keyFile, json_encode([
            'type' => 'service_account',
            'private_key' => $pem,
            'client_email' => 'vertex-prueba@proyecto-prueba.iam.gserviceaccount.com',
            'token_uri' => self::TOKEN_URI,
        ]));
        config(['services.google_cloud.credentials' => $this->keyFile]);
    }

    /** Como en el servidor sin llave: no hay metadata server. */
    private function withoutGoogleCredentials(): void
    {
        Http::fake(['metadata.google.internal/*' => Http::failedConnection('Could not resolve host: metadata.google.internal')]);
    }

    private function warmUp(?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->user(UserRole::MEDICO))->postJson(route('interpretations.ai-warmup'));
    }

    private function assertNoInternals(TestResponse $response): void
    {
        foreach (self::INTERNAL as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $response->getContent(), "La respuesta filtra «{$word}».");
        }
    }

    /** Estudio con una carga DICOM local que ya tiene PNG derivados en un disco simulado. */
    private function studyWithImage(): array
    {
        Storage::fake('local');
        Storage::disk('local')->put('dicom/prueba/corte-0.png', 'png-ficticio');
        $study = $this->study([$this->service('Mastografía bilateral')]);
        $image = StudyImage::create([
            'study_id' => $study->id,
            'status' => 'ready',
            'disk' => 'local',
            'modality' => 'MG',
            'png_paths' => ['dicom/prueba/corte-0.png'],
            'image_count' => 1,
        ]);

        return [$study, $image];
    }

    private function queueAndRun(User $user, Study $study, StudyImage $image): TestResponse
    {
        $this->seed(AiModelsSeeder::class);
        app(AiCreditService::class)->clinicWallet()->update(['balance' => 100, 'grace_limit' => 0]);

        $analysis = $this->actingAs($user)
            ->postJson(route('interpretations.ai-assist', $study), ['study_image_id' => $image->id])
            ->assertOk()
            ->json('analysis');

        return $this->actingAs($user)->postJson(route('interpretations.ai-assist.run', [$study, $analysis['id']]));
    }

    // ── Pre-calentamiento ─────────────────────────────────────────────────────────────────────

    public function test_sin_credencial_el_precalentamiento_dice_que_no_esta_disponible_sin_detalles(): void
    {
        $this->withoutGoogleCredentials();
        Log::spy();

        $response = $this->warmUp()->assertOk()->assertExactJson([
            'warm' => false,
            'available' => false,
            'message' => MedGemmaService::MSG_UNAVAILABLE,
        ]);

        $this->assertNoInternals($response);
        // El detalle técnico sí queda en el log, para sistemas.
        Log::shouldHaveReceived('warning')->withArgs(fn (string $msg, array $ctx = []) => str_contains($ctx['error'] ?? '', 'GOOGLE_VERTEX_CREDENTIALS'));
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'vertexai.goog'));
    }

    public function test_con_la_llave_y_el_modelo_despierto_dice_listo(): void
    {
        $this->useFakeServiceAccountKey();
        Http::fake([
            self::TOKEN_URI => Http::response(['access_token' => 'tok-sa', 'expires_in' => 3600]),
            self::ENDPOINT => Http::response(['predictions' => []]),
        ]);

        $this->warmUp()->assertOk()->assertExactJson(['warm' => true, 'available' => true]);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'vertexai.goog') && $r->hasHeader('Authorization', 'Bearer tok-sa'));
    }

    public function test_un_429_o_un_5xx_es_arranque_en_frio_y_se_sigue_esperando(): void
    {
        $this->useFakeServiceAccountKey();
        Http::fake([
            self::TOKEN_URI => Http::response(['access_token' => 'tok-sa', 'expires_in' => 3600]),
            self::ENDPOINT => Http::sequence()
                ->push(['error' => 'scale-up in progress'], 429)
                ->push('upstream connect error', 503),
        ]);

        $this->warmUp()->assertOk()->assertExactJson(['warm' => false, 'available' => true]);
        $this->warmUp()->assertOk()->assertExactJson(['warm' => false, 'available' => true]);
    }

    public function test_un_timeout_es_arranque_en_frio(): void
    {
        $this->useFakeServiceAccountKey();
        Http::fake([
            self::TOKEN_URI => Http::response(['access_token' => 'tok-sa', 'expires_in' => 3600]),
            self::ENDPOINT => Http::failedConnection('Operation timed out after 8000 milliseconds'),
        ]);

        $this->warmUp()->assertOk()->assertExactJson(['warm' => false, 'available' => true]);
    }

    public function test_un_403_del_endpoint_no_se_espera_y_se_avisa(): void
    {
        $this->useFakeServiceAccountKey();
        Http::fake([
            self::TOKEN_URI => Http::response(['access_token' => 'tok-sa', 'expires_in' => 3600]),
            self::ENDPOINT => Http::response(['error' => ['message' => 'Permission aiplatform.endpoints.predict denied']], 403),
        ]);

        $response = $this->warmUp()->assertOk()->assertJson(['warm' => false, 'available' => false, 'message' => MedGemmaService::MSG_UNAVAILABLE]);
        $this->assertNoInternals($response);
        $this->assertStringNotContainsString('Permission', $response->getContent());
    }

    public function test_el_precalentamiento_sigue_pidiendo_el_permiso_de_apoyo(): void
    {
        $this->withoutGoogleCredentials();

        $this->warmUp($this->user(UserRole::RECEPCION))->assertForbidden();
    }

    // ── Análisis ──────────────────────────────────────────────────────────────────────────────

    public function test_un_analisis_sin_credencial_termina_en_error_llano_y_el_detalle_va_al_log(): void
    {
        $this->withoutGoogleCredentials();
        Log::spy();
        [$study, $image] = $this->studyWithImage();
        $user = $this->user(UserRole::MEDICO);

        $run = $this->queueAndRun($user, $study, $image)
            ->assertStatus(422)
            ->assertJsonPath('analysis.status', 'error')
            ->assertJsonPath('analysis.error_message', MedGemmaService::MSG_UNAVAILABLE);
        $this->assertNoInternals($run);

        // En la base también queda el mensaje llano; el técnico, en el log.
        $this->assertSame(MedGemmaService::MSG_UNAVAILABLE, StudyAiAnalysis::sole()->error_message);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $msg, array $ctx = []) => $msg === 'MedGemma análisis falló'
            && str_contains($ctx['error'] ?? '', 'GOOGLE_VERTEX_CREDENTIALS'));

        // El sondeo de la pantalla ve el error (termina de esperar) sin detalles internos.
        $list = $this->actingAs($user)->getJson(route('interpretations.ai-analyses', $study))
            ->assertOk()
            ->assertJsonPath('analyses.0.status', 'error')
            ->assertJsonPath('analyses.0.error_message', MedGemmaService::MSG_UNAVAILABLE);
        $this->assertNoInternals($list);
    }

    public function test_un_error_de_vertex_con_cuerpo_tampoco_llega_a_la_pantalla(): void
    {
        $this->useFakeServiceAccountKey();
        Http::fake([
            self::TOKEN_URI => Http::response(['access_token' => 'tok-sa', 'expires_in' => 3600]),
            self::ENDPOINT => Http::response(['error' => ['message' => 'Endpoint projects/123/locations/us-central1/endpoints/mg-prueba not found']], 404),
        ]);
        [$study, $image] = $this->studyWithImage();

        $run = $this->queueAndRun($this->user(UserRole::MEDICO), $study, $image)
            ->assertStatus(422)
            ->assertJsonPath('analysis.error_message', MedGemmaService::MSG_UNAVAILABLE);
        $this->assertNoInternals($run);
        $this->assertStringNotContainsString('projects/123', $run->getContent());
    }

    public function test_con_la_llave_el_analisis_queda_listo(): void
    {
        $this->useFakeServiceAccountKey();
        Http::fake([
            self::TOKEN_URI => Http::response(['access_token' => 'tok-sa', 'expires_in' => 3600]),
            self::ENDPOINT => Http::response(['predictions' => ['choices' => [['message' => [
                'content' => "TÉCNICA: Mastografía ficticia.\nHALLAZGOS: Sin cambios.\nIMPRESIÓN: Borrador de prueba.",
            ]]]]]),
        ]);
        [$study, $image] = $this->studyWithImage();

        $this->queueAndRun($this->user(UserRole::MEDICO), $study, $image)
            ->assertOk()
            ->assertJsonPath('analysis.status', 'ready')
            ->assertJsonPath('analysis.error_message', null);

        $this->assertStringStartsWith('TÉCNICA', StudyAiAnalysis::sole()->result_text);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'vertexai.goog') && $r->hasHeader('Authorization', 'Bearer tok-sa'));
    }

    public function test_los_errores_viejos_guardados_con_detalle_tecnico_se_muestran_llanos(): void
    {
        [$study, $image] = $this->studyWithImage();
        $user = $this->user(UserRole::MEDICO);
        StudyAiAnalysis::create([
            'study_id' => $study->id, 'study_image_id' => $image->id, 'feature' => 'apoyo_interpretacion',
            'model' => 'medgemma-radiology', 'status' => 'error', 'created_by' => $user->id,
            'error_message' => 'No se pudo obtener el token de la cuenta de servicio para Vertex (¿fuera de Cloud Run?).',
        ]);

        $list = $this->actingAs($user)->getJson(route('interpretations.ai-analyses', $study))
            ->assertOk()
            ->assertJsonPath('analyses.0.error_message', MedGemmaService::MSG_UNAVAILABLE);
        $this->assertNoInternals($list);
    }

    public function test_los_mensajes_que_si_son_para_el_medico_se_conservan(): void
    {
        $this->assertSame(MedGemmaService::MSG_NO_IMAGES, MedGemmaService::publicMessage(MedGemmaService::MSG_NO_IMAGES));
        $this->assertSame(MedGemmaService::MSG_STILL_WAKING, MedGemmaService::publicMessage(MedGemmaService::MSG_STILL_WAKING));
        $this->assertSame(MedGemmaService::MSG_UNAVAILABLE, MedGemmaService::publicMessage('MedGemma (Vertex) error 403: {"error":…}'));
        $this->assertSame(MedGemmaService::MSG_UNAVAILABLE, MedGemmaService::publicMessage(null));
    }

    public function test_si_la_imagen_ya_no_existe_lo_dice(): void
    {
        $this->withoutGoogleCredentials();
        [$study, $image] = $this->studyWithImage();
        $user = $this->user(UserRole::MEDICO);
        $analysis = StudyAiAnalysis::create([
            'study_id' => $study->id, 'study_image_id' => $image->id, 'feature' => 'apoyo_interpretacion',
            'model' => 'medgemma-radiology', 'status' => 'processing', 'created_by' => $user->id,
        ]);
        $image->delete();

        $this->actingAs($user)->postJson(route('interpretations.ai-assist.run', [$study, $analysis->id]))
            ->assertStatus(422)
            ->assertJsonPath('analysis.error_message', 'La imagen del estudio ya no existe.');
    }
}

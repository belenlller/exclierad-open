<?php

namespace Tests\Unit;

use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\Services\AnthropicClient;
use App\Domain\Ai\Services\GoogleCloudToken;
use App\Domain\Clinical\Services\MedGemmaService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * En un servidor propio no existe el metadata server de Google, así que
 * Claude en Vertex (estructura del dictado) y MedGemma necesitan una llave de cuenta de servicio.
 */
class GoogleCloudTokenTest extends TestCase
{
    private const TOKEN_URI = 'https://oauth2.googleapis.com/token';

    private ?string $keyFile = null;

    private string $publicKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget(GoogleCloudToken::CACHE_KEY);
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
        $this->publicKey = openssl_pkey_get_details($pkey)['key'];

        $this->keyFile = tempnam(sys_get_temp_dir(), 'sa-test-');
        file_put_contents($this->keyFile, json_encode([
            'type' => 'service_account',
            'project_id' => 'proyecto-prueba',
            'private_key_id' => 'kid-prueba',
            'private_key' => $pem,
            'client_email' => 'vertex-prueba@proyecto-prueba.iam.gserviceaccount.com',
            'token_uri' => self::TOKEN_URI,
        ]));
        config(['services.google_cloud.credentials' => $this->keyFile]);
    }

    public function test_service_account_key_signs_a_valid_jwt_and_caches_the_token(): void
    {
        $this->useFakeServiceAccountKey();
        Http::fake([self::TOKEN_URI => Http::response(['access_token' => 'tok-sa', 'expires_in' => 3599])]);

        $this->assertSame('tok-sa', GoogleCloudToken::get());
        $this->assertSame('tok-sa', GoogleCloudToken::get());

        Http::assertSentCount(1);
        Http::assertSent(function (Request $r) {
            if ($r->url() !== self::TOKEN_URI || $r['grant_type'] !== 'urn:ietf:params:oauth:grant-type:jwt-bearer') {
                return false;
            }
            [$h, $c, $s] = explode('.', $r['assertion']);
            $dec = fn (string $p) => base64_decode(strtr($p, '-_', '+/'));
            $header = json_decode($dec($h), true);
            $claims = json_decode($dec($c), true);

            return $header['alg'] === 'RS256'
                && $header['kid'] === 'kid-prueba'
                && $claims['iss'] === 'vertex-prueba@proyecto-prueba.iam.gserviceaccount.com'
                && $claims['aud'] === self::TOKEN_URI
                && $claims['scope'] === GoogleCloudToken::SCOPE
                && $claims['exp'] > $claims['iat']
                && openssl_verify("{$h}.{$c}", $dec($s), $this->publicKey, OPENSSL_ALGO_SHA256) === 1;
        });
    }

    public function test_a_rejected_key_is_not_cached_and_the_next_call_retries(): void
    {
        $this->useFakeServiceAccountKey();
        Http::fake([self::TOKEN_URI => Http::sequence()
            ->push(['error' => 'invalid_grant', 'error_description' => 'detalle'], 400)
            ->push(['access_token' => 'tok-2', 'expires_in' => 3600])]);

        try {
            GoogleCloudToken::get();
            $this->fail('Debió lanzar AiProviderException');
        } catch (AiProviderException $e) {
            $this->assertStringContainsString('invalid_grant', $e->getMessage());
            $this->assertStringNotContainsString('detalle', $e->getMessage());
        }
        $this->assertFalse(Cache::has(GoogleCloudToken::CACHE_KEY));

        $this->assertSame('tok-2', GoogleCloudToken::get());
    }

    public function test_missing_key_file_fails_clearly_without_trying_the_metadata_server(): void
    {
        config(['services.google_cloud.credentials' => '/ruta/que/no/existe/sa.json']);
        Http::fake();

        $this->expectException(AiProviderException::class);
        $this->expectExceptionMessage('no existe o no es legible');
        try {
            GoogleCloudToken::get();
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_without_key_it_uses_the_metadata_server_like_cloud_run(): void
    {
        config(['services.google_cloud.credentials' => null]);
        Http::fake(['metadata.google.internal/*' => Http::response(['access_token' => 'tok-meta', 'expires_in' => 3000])]);

        $this->assertSame('tok-meta', GoogleCloudToken::get());
        Http::assertSent(fn (Request $r) => $r->hasHeader('Metadata-Flavor', 'Google'));
    }

    public function test_without_key_nor_metadata_server_the_error_says_what_to_configure(): void
    {
        config(['services.google_cloud.credentials' => null]);
        Http::fake(['metadata.google.internal/*' => Http::failedConnection('Could not resolve host')]);

        $this->expectException(AiProviderException::class);
        $this->expectExceptionMessage('GOOGLE_VERTEX_CREDENTIALS');
        GoogleCloudToken::get();
    }

    public function test_anthropic_client_on_vertex_authenticates_with_the_service_account_token(): void
    {
        $this->useFakeServiceAccountKey();
        config([
            'services.anthropic.use_vertex' => true,
            'services.anthropic.vertex_region' => 'global',
            'services.anthropic.vertex_project' => 'proyecto-prueba',
        ]);
        Http::fake([
            self::TOKEN_URI => Http::response(['access_token' => 'tok-sa', 'expires_in' => 3600]),
            'aiplatform.googleapis.com/*' => Http::response([
                'content' => [['type' => 'tool_use', 'name' => 'responder', 'input' => ['r' => 'OK']]],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 3],
            ]),
        ]);

        $tool = ['name' => 'responder', 'description' => 'x', 'input_schema' => ['type' => 'object', 'properties' => ['r' => ['type' => 'string']]]];
        $out = app(AnthropicClient::class)->structured('claude-opus-5-5', 'Di OK', $tool, null, 64);

        $this->assertSame(['r' => 'OK'], $out['data']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/publishers/anthropic/models/claude-opus-5-5:rawPredict')
            && $r->hasHeader('Authorization', 'Bearer tok-sa'));
    }

    public function test_medgemma_warm_up_reaches_the_endpoint_with_the_service_account_token(): void
    {
        $this->useFakeServiceAccountKey();
        config(['services.medgemma' => [
            'project_id' => 'proyecto-prueba',
            'location' => 'us-central1',
            'endpoint_id' => 'mg-prueba',
            'dedicated_dns' => 'mg-prueba.prediction.vertexai.goog',
        ]]);
        Http::fake([
            self::TOKEN_URI => Http::response(['access_token' => 'tok-sa', 'expires_in' => 3600]),
            'mg-prueba.prediction.vertexai.goog/*' => Http::response(['predictions' => []]),
        ]);

        $this->assertSame(['warm' => true, 'available' => true], app(MedGemmaService::class)->warmUp());
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'mg-prueba.prediction.vertexai.goog')
            && $r->hasHeader('Authorization', 'Bearer tok-sa'));
    }
}

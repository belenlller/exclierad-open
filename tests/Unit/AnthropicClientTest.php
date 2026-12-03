<?php

namespace Tests\Unit;

use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\Services\AnthropicClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Claude Opus 5.5 rechaza tool_choice "tool"/"any" y `temperature`: el cliente manda "auto" + una
 * sola herramienta, reintenta UNA vez si no llega tool_use, y usa el host sin región para `global`.
 */
class AnthropicClientTest extends TestCase
{
    private const TOOL = [
        'name' => 'registrar_interpretacion',
        'description' => 'Estructura el dictado.',
        'input_schema' => [
            'type' => 'object',
            'properties' => ['hallazgos' => ['type' => 'string']],
            'required' => ['hallazgos'],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.anthropic.use_vertex' => true,
            'services.anthropic.vertex_region' => 'global',
            'services.anthropic.vertex_project' => 'proyecto-prueba',
        ]);
    }

    private function toolUseResponse(): array
    {
        return [
            'content' => [
                ['type' => 'thinking', 'thinking' => '...'],
                ['type' => 'tool_use', 'name' => 'registrar_interpretacion', 'input' => ['hallazgos' => 'Sin alteraciones.']],
            ],
            'stop_reason' => 'tool_use',
            'usage' => ['input_tokens' => 100, 'output_tokens' => 20],
        ];
    }

    private function textOnlyResponse(): array
    {
        return [
            'content' => [['type' => 'text', 'text' => 'Aquí está el reporte...']],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 90, 'output_tokens' => 10],
        ];
    }

    private function fakeMetadataToken(): array
    {
        return ['metadata.google.internal/*' => Http::response(['access_token' => 'tok-prueba'])];
    }

    public function test_payload_uses_auto_tool_choice_and_no_temperature(): void
    {
        Http::fake($this->fakeMetadataToken() + [
            'aiplatform.googleapis.com/*' => Http::response($this->toolUseResponse()),
        ]);

        $out = (new AnthropicClient)->structured('claude-opus-5-5', 'dictado', self::TOOL, 'Eres radiólogo.');

        $this->assertSame(['hallazgos' => 'Sin alteraciones.'], $out['data']);
        Http::assertSent(function (Request $r) {
            if (! str_contains($r->url(), 'rawPredict')) {
                return false;
            }
            $body = $r->data();

            return $body['tool_choice'] === ['type' => 'auto']
                && ! array_key_exists('temperature', $body)
                && count($body['tools']) === 1
                && str_contains($body['system'], 'Eres radiólogo.')
                && str_contains($body['system'], '`registrar_interpretacion`')
                && $body['anthropic_version'] === 'vertex-2023-10-16';
        });
    }

    public function test_retries_once_when_response_has_no_tool_use(): void
    {
        Http::fake($this->fakeMetadataToken() + [
            'aiplatform.googleapis.com/*' => Http::sequence()
                ->push($this->textOnlyResponse())
                ->push($this->toolUseResponse()),
        ]);

        $out = (new AnthropicClient)->structured('claude-opus-5-5', 'dictado', self::TOOL);

        $this->assertSame(['hallazgos' => 'Sin alteraciones.'], $out['data']);
        // Tokens de ambos intentos se suman para el cobro.
        $this->assertSame(190, $out['input_tokens']);
        $this->assertSame(30, $out['output_tokens']);

        $calls = Http::recorded(fn (Request $r) => str_contains($r->url(), 'rawPredict'))->values();
        $this->assertCount(2, $calls);
        $this->assertStringContainsString('RECORDATORIO', $calls[1][0]->data()['messages'][0]['content']);
    }

    public function test_throws_after_single_retry_without_tool_use(): void
    {
        Http::fake($this->fakeMetadataToken() + [
            'aiplatform.googleapis.com/*' => Http::sequence()
                ->push($this->textOnlyResponse())
                ->push($this->textOnlyResponse())
                ->push($this->toolUseResponse()),
        ]);

        try {
            (new AnthropicClient)->structured('claude-opus-5-5', 'dictado', self::TOOL);
            $this->fail('Debió lanzar AiProviderException');
        } catch (AiProviderException $e) {
            $this->assertStringContainsString('salida estructurada', $e->getMessage());
        }

        $this->assertCount(2, Http::recorded(fn (Request $r) => str_contains($r->url(), 'rawPredict')));
    }

    public function test_global_region_uses_host_without_region_prefix(): void
    {
        Http::fake($this->fakeMetadataToken() + [
            'aiplatform.googleapis.com/*' => Http::response($this->toolUseResponse()),
        ]);

        (new AnthropicClient)->structured('claude-opus-5-5', 'dictado', self::TOOL);

        Http::assertSent(fn (Request $r) => $r->url() ===
            'https://aiplatform.googleapis.com/v1/projects/proyecto-prueba/locations/global/publishers/anthropic/models/claude-opus-5-5:rawPredict'
            && $r->hasHeader('Authorization', 'Bearer tok-prueba'));
    }
}

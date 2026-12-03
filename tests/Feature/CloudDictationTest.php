<?php

namespace Tests\Feature;

use App\Domain\Ai\Exceptions\NoDictationException;
use App\Domain\Ai\Services\AiCreditService;
use App\Enums\UserRole;
use App\Models\AiUsageLog;
use App\Models\Branch;
use App\Models\Study;
use App\Models\User;
use Database\Seeders\AiModelsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\Feature\Concerns\SynthesizesAudio;
use Tests\TestCase;

/**
 * Dictado en la nube (DICTATION_PROVIDER=cloud): si no hay dictado no se llena nada, y el modelo nunca
 * completa técnica, hallazgos, impresión, diagnósticos ni códigos que no se dictaron (2026-11-20: un tono
 * en una mastografía devolvió «tomografía de tórax… sin hallazgos patológicos», CIE Z01.6).
 * ffmpeg, Gemini y Claude están simulados; audio, estudios y textos son ficticios.
 */
class CloudDictationTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;
    use SynthesizesAudio;

    private const TRANSCRIBE = '*/models/gemini-3.1-flash-lite:generateContent';

    private const STRUCTURE = '*/models/gemini-3.1-pro-preview:generateContent';

    /** El informe que se inventó con el tono. */
    private const INVENTED = [
        'hay_dictado' => true,
        'tecnica' => 'Estudio de tomografía computada de tórax simple.',
        'hallazgos' => 'Sin hallazgos patológicos.',
        'impresion' => 'Estudio dentro de límites normales.',
        'diagnosticos' => [['termino' => 'Examen radiológico', 'codigo_cie' => 'Z01.6']],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.dictation.provider' => 'cloud',
            // En el servidor la estructura no puede ir por Opus en Vertex sin llave: se prueba Gemini y Opus.
            'services.dictation.structure_provider' => 'gemini',
            'services.gemini.api_key' => 'clave-de-prueba',
            // Cualquier ejecutable sirve: Process está simulado.
            'services.dictation.local.ffmpeg' => PHP_BINARY,
        ]);
        $this->seed(AiModelsSeeder::class);
        app(AiCreditService::class)->clinicWallet()->update(['balance' => 100, 'grace_limit' => 0]);
        $this->registerSqliteCharLength();
        $this->ffmpegReturns($this->speechLike(2));
        // Cualquier petición que no esté simulada revienta la prueba: nunca se llama a la IA real.
        Http::preventStrayRequests();
    }

    /** matchDiagnoses ordena con CHAR_LENGTH (MySQL); SQLite no la trae. Solo para la conexión de prueba. */
    private function registerSqliteCharLength(): void
    {
        $pdo = DB::connection()->getPdo();
        $fn = fn ($value) => mb_strlen((string) $value);
        method_exists($pdo, 'createFunction')
            ? $pdo->createFunction('CHAR_LENGTH', $fn, 1)
            : $pdo->sqliteCreateFunction('CHAR_LENGTH', $fn, 1);
    }

    private function ffmpegReturns(array $samples): void
    {
        $pcm = $this->pcm($samples);
        Process::fake(['*' => Process::result(output: $pcm)]);
    }

    private function gemini(string $text): array
    {
        return [
            'candidates' => [['content' => ['parts' => [['text' => $text]]]]],
            'usageMetadata' => ['promptTokenCount' => 20, 'candidatesTokenCount' => 10],
        ];
    }

    /** Transcripción y estructura simuladas (Gemini en ambos pasos). */
    private function fakeCloud(string $transcription, ?array $structure = null): void
    {
        Http::fake([
            self::TRANSCRIBE => Http::response($this->gemini($transcription)),
            self::STRUCTURE => Http::response($this->gemini(json_encode($structure ?? self::INVENTED, JSON_UNESCAPED_UNICODE))),
        ]);
    }

    private function dictate(?User $user = null, array $extra = []): TestResponse
    {
        return $this->actingAs($user ?? $this->user(UserRole::MEDICO))
            ->postJson(route('interpretations.dictate'), [
                'audio' => UploadedFile::fake()->create('dictado.webm', 40, 'audio/webm'),
            ] + $extra);
    }

    private function assertNoDictation(TestResponse $response): void
    {
        $response->assertStatus(422)
            ->assertExactJson(['error' => NoDictationException::MESSAGE, 'reason' => 'no_dictation'])
            ->assertJsonMissingPath('structured');
    }

    private function structureWasCalled(): bool
    {
        return Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'gemini-3.1-pro-preview'))->isNotEmpty();
    }

    // ── Sin dictado no se llena nada ─────────────────────────────────────────────────────────────

    public function test_el_caso_reportado_un_tono_no_sale_a_la_nube_ni_llena_campos(): void
    {
        $this->ffmpegReturns($this->tone(440, 4));
        $this->fakeCloud('Estudio de tomografía computada de tórax simple, sin hallazgos patológicos.');

        $this->assertNoDictation($this->dictate());

        Http::assertNothingSent();
        $this->assertSame(0, AiUsageLog::count()); // ni se cobra
    }

    public function test_pitidos_tampoco(): void
    {
        $this->ffmpegReturns($this->beeps(4));
        $this->fakeCloud('Hallazgos normales.');

        $this->assertNoDictation($this->dictate());
        Http::assertNothingSent();
    }

    public function test_silencio_tampoco(): void
    {
        $this->ffmpegReturns($this->silence(3));
        $this->fakeCloud('');

        $this->assertNoDictation($this->dictate());
        Http::assertNothingSent();
    }

    public function test_transcripcion_vacia_no_se_estructura(): void
    {
        $this->fakeCloud('');

        $this->assertNoDictation($this->dictate());
        $this->assertFalse($this->structureWasCalled());
    }

    public function test_el_transcriptor_dice_que_no_hay_voz(): void
    {
        $this->fakeCloud('SIN_DICTADO');

        $this->assertNoDictation($this->dictate());
        $this->assertFalse($this->structureWasCalled());
        // La instrucción del transcriptor pide el marcador cuando no hay voz.
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'gemini-3.1-flash-lite')
            && str_contains(json_encode($r->data(), JSON_UNESCAPED_UNICODE), 'SIN_DICTADO'));
    }

    public function test_solo_ruido_o_muletillas_no_se_estructura(): void
    {
        $this->fakeCloud('Eh… mmm… (ruido de fondo) este, bueno.');

        $this->assertNoDictation($this->dictate());
        $this->assertFalse($this->structureWasCalled());
    }

    public function test_el_modelo_describe_el_audio_en_vez_de_transcribir(): void
    {
        $this->fakeCloud('El audio contiene únicamente un tono continuo, sin voz.');

        $this->assertNoDictation($this->dictate());
        $this->assertFalse($this->structureWasCalled());
    }

    public function test_si_el_modelo_dice_que_no_es_un_dictado_no_se_llena_nada(): void
    {
        $this->fakeCloud('Hola, ¿se escucha? A ver, otra vez.', ['hay_dictado' => false, 'tecnica' => '', 'hallazgos' => '', 'impresion' => '', 'diagnosticos' => []]);

        $this->assertNoDictation($this->dictate());
        $this->assertTrue($this->structureWasCalled());
    }

    public function test_si_todo_lo_que_devuelve_el_modelo_es_inventado_no_se_llena_nada(): void
    {
        // El texto pasa la primera revisión pero no es un informe; el modelo inventa uno completo.
        $this->fakeCloud('Hola, ¿se escucha? A ver, otra vez.');

        $this->assertNoDictation($this->dictate());
    }

    // ── El modelo no completa lo que no se dictó ─────────────────────────────────────────────────

    public function test_un_dictado_parcial_no_produce_conclusion_tecnica_ni_codigos_inventados(): void
    {
        $this->fakeCloud(
            'Hallazgos. Nódulo de 8 mm en el cuadrante superior externo de la mama derecha, de bordes circunscritos.',
            [
                'hay_dictado' => true,
                'tecnica' => 'Estudio de tomografía computada de tórax simple.',
                'hallazgos' => 'Nódulo de 8 mm en el cuadrante superior externo de la mama derecha, de bordes circunscritos.',
                'impresion' => 'Sin hallazgos patológicos.',
                'diagnosticos' => [['termino' => 'Examen radiológico', 'codigo_cie' => 'Z01.6']],
            ],
        );

        $this->dictate()
            ->assertOk()
            ->assertJsonPath('structured.tecnica', '')
            ->assertJsonPath('structured.hallazgos', 'Nódulo de 8 mm en el cuadrante superior externo de la mama derecha, de bordes circunscritos.')
            ->assertJsonPath('structured.impresion', '')
            ->assertJsonPath('structured.diagnoses', [])
            ->assertJsonPath('structured.tecnica_sugerida', false)
            ->assertJsonPath('structured.impresion_sugerida', false)
            ->assertJsonPath('structured.omitted', 3);
    }

    public function test_lo_mismo_con_opus_como_proveedor_de_estructura(): void
    {
        config([
            'services.dictation.structure_provider' => 'opus',
            'services.anthropic.use_vertex' => false,
            'services.anthropic.api_key' => 'clave-de-prueba',
        ]);
        Http::fake([
            self::TRANSCRIBE => Http::response($this->gemini('Hallazgos: quiste simple en la mama izquierda.')),
            'api.anthropic.com/*' => Http::response([
                'content' => [['type' => 'tool_use', 'name' => 'registrar_interpretacion', 'input' => [
                    'hay_dictado' => true,
                    'tecnica' => 'Mastografía bilateral digital.',
                    'hallazgos' => 'Quiste simple en la mama izquierda.',
                    'impresion' => 'BI-RADS 2, hallazgos benignos.',
                    'diagnosticos' => [['termino' => 'Quiste simple de mama izquierda', 'codigo_cie' => 'N60.0']],
                ]]],
                'usage' => ['input_tokens' => 50, 'output_tokens' => 30],
            ]),
        ]);

        $response = $this->dictate()
            ->assertOk()
            ->assertJsonPath('structured.tecnica', '')
            ->assertJsonPath('structured.hallazgos', 'Quiste simple en la mama izquierda.')
            ->assertJsonPath('structured.impresion', '')
            ->assertJsonPath('structured.diagnoses.0.description', 'Quiste simple de mama izquierda')
            ->assertJsonPath('structured.diagnoses.0.code', '—'); // el código no se dictó

        $this->assertCount(1, $response->json('structured.diagnoses'));
        // La herramienta ya no tiene dónde «sugerir»: solo separa.
        Http::assertSent(function (HttpRequest $r) {
            if (! str_contains($r->url(), 'api.anthropic.com')) {
                return false;
            }
            $props = $r['tools'][0]['input_schema']['properties'];

            return isset($props['hay_dictado']) && ! isset($props['impresion_sugerida']) && ! isset($props['tecnica_sugerida'])
                && str_contains($r['system'], 'Nunca escribas técnica');
        });
    }

    public function test_el_camino_normal_queda_intacto(): void
    {
        $dictado = 'Técnica: se realizaron proyecciones craneocaudal y oblicua mediolateral de ambas mamas. '
            .'Hallazgos: patrón glandular heterogéneamente denso. No se observan masas ni microcalcificaciones sospechosas. '
            .'Impresión diagnóstica: BI-RADS 1, negativo.';
        $this->fakeCloud($dictado, [
            'hay_dictado' => true,
            'tecnica' => 'Se realizaron proyecciones craneocaudal y oblicua mediolateral de ambas mamas.',
            'hallazgos' => 'Patrón glandular heterogéneamente denso. No se observan masas ni microcalcificaciones sospechosas.',
            'impresion' => 'BI-RADS 1, negativo.',
            'diagnosticos' => [],
        ]);

        $this->dictate()
            ->assertOk()
            ->assertJsonPath('text', $dictado)
            ->assertJsonPath('structured.tecnica', 'Se realizaron proyecciones craneocaudal y oblicua mediolateral de ambas mamas.')
            ->assertJsonPath('structured.hallazgos', 'Patrón glandular heterogéneamente denso. No se observan masas ni microcalcificaciones sospechosas.')
            ->assertJsonPath('structured.impresion', 'BI-RADS 1, negativo.')
            ->assertJsonPath('structured.omitted', 0);

        $this->assertSame(2, AiUsageLog::where('is_error', false)->count()); // transcripción y estructura
    }

    public function test_si_la_estructura_falla_se_devuelve_el_texto_dictado(): void
    {
        Http::fake([
            self::TRANSCRIBE => Http::response($this->gemini('Hallazgos: sin alteraciones.')),
            self::STRUCTURE => Http::response(['error' => ['message' => 'detalle interno del proveedor']], 503),
        ]);

        $response = $this->dictate()
            ->assertOk()
            ->assertJsonPath('text', 'Hallazgos: sin alteraciones.')
            ->assertJsonPath('structured', null);
        $this->assertStringNotContainsString('detalle interno', $response->getContent());
    }

    public function test_un_error_de_transcripcion_no_manda_detalles_al_navegador(): void
    {
        Http::fake([self::TRANSCRIBE => Http::response(['error' => ['message' => 'API key de prueba inválida']], 400)]);

        $response = $this->dictate()->assertStatus(422)->assertJsonMissingPath('detail');
        $this->assertStringNotContainsString('API key', $response->getContent());
        $this->assertStringNotContainsString('Gemini', $response->getContent());
    }

    public function test_sin_ffmpeg_sigue_protegido_por_la_transcripcion(): void
    {
        config(['services.dictation.local.ffmpeg' => '/ruta/que/no/existe/ffmpeg']);
        $this->fakeCloud('');

        $this->assertNoDictation($this->dictate());
        $this->assertFalse($this->structureWasCalled());
    }

    // ── El tipo de estudio sale del estudio abierto ─────────────────────────────────────────────

    public function test_el_tipo_de_estudio_sale_del_estudio_abierto(): void
    {
        $mammo = $this->service('Mastografía bilateral');
        $study = $this->study([$this->service('Ultrasonido de mama'), $mammo]);
        $this->fakeCloud('Hallazgos: sin masas.', ['hay_dictado' => true, 'tecnica' => '', 'hallazgos' => 'Sin masas.', 'impresion' => '', 'diagnosticos' => []]);

        $this->dictate(extra: ['study_id' => $study->id, 'study_type_id' => $mammo->id])->assertOk();

        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'gemini-3.1-pro-preview')
            && str_contains(json_encode($r->data(), JSON_UNESCAPED_UNICODE), 'El estudio abierto en el sistema es «Mastografía bilateral»')
            && ! str_contains(json_encode($r->data(), JSON_UNESCAPED_UNICODE), 'Ultrasonido de mama'));
    }

    public function test_un_tipo_que_no_es_del_estudio_se_rechaza(): void
    {
        $study = $this->study([$this->service('Mastografía bilateral')]);
        $other = $this->service('Tomografía de tórax');
        $this->fakeCloud('Hallazgos: sin masas.');

        $this->dictate(extra: ['study_id' => $study->id, 'study_type_id' => $other->id])->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_no_se_lee_el_tipo_de_un_estudio_de_otra_sede(): void
    {
        $study = $this->study([$this->service('Mastografía bilateral')]);
        $study->update(['branch_id' => Branch::create(['name' => 'Otra sucursal de prueba'])->id]);
        $this->fakeCloud('Hallazgos: sin masas.');

        // El técnico puede dictar, pero solo ve estudios de su sede (StudyPolicy::view).
        $this->dictate($this->user(UserRole::TECNICO), ['study_id' => $study->id])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_sin_estudio_abierto_el_dictado_sigue_funcionando(): void
    {
        $this->fakeCloud('Hallazgos: sin masas.', ['hay_dictado' => true, 'tecnica' => '', 'hallazgos' => 'Sin masas.', 'impresion' => '', 'diagnosticos' => []]);

        $this->dictate()->assertOk()->assertJsonPath('structured.hallazgos', 'Sin masas.');
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'gemini-3.1-pro-preview')
            && ! str_contains(json_encode($r->data(), JSON_UNESCAPED_UNICODE), 'El estudio abierto'));
    }

    public function test_el_permiso_de_dictar_sigue_siendo_el_mismo(): void
    {
        $this->fakeCloud('Hallazgos: sin masas.');

        $this->dictate($this->user(UserRole::RECEPCION))->assertForbidden();
        Http::assertNothingSent();
    }
}

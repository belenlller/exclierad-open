<?php

namespace Tests\Feature;

use App\Domain\Ai\Services\AiCreditService;
use App\Enums\UserRole;
use App\Models\AiUsageLog;
use App\Models\AiWalletTransaction;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * Dictado 100 % local (DICTATION_PROVIDER=local), como se usa desde el navegador: fragmentos de audio
 * (webm de Chrome, mp4 de Safari) que ffmpeg pasa a WAV 16 kHz y whisper.cpp transcribe en 127.0.0.1;
 * al final, la estructura por comandos de voz. Sin créditos, sin hosts externos y, si el servicio local
 * cae, sin caer a la nube. ffmpeg y whisper están simulados; audio y textos ficticios.
 */
class LocalDictationTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    private const WHISPER = 'http://127.0.0.1:8178/inference';

    private const DICTADO = ' Técnica. Tomografía de tórax simple.'."\n".' Hallazgos. Nódulo pulmonar de ocho milímetros. '
        .'Punto y aparte. Sin derrame pleural. Impresión diagnóstica. Nódulo pulmonar solitario.'."\n";

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.dictation.provider' => 'local',
            'services.dictation.local.url' => 'http://127.0.0.1:8178',
            // Cualquier ejecutable sirve: Process está simulado.
            'services.dictation.local.ffmpeg' => PHP_BINARY,
        ]);
        $this->ffmpegReturnsSeconds(3);
        // Cualquier petición que no esté simulada (Gemini, Vertex, Anthropic…) revienta la prueba.
        Http::preventStrayRequests();
    }

    /** ffmpeg simulado: PCM 16 kHz mono de N segundos. */
    private function ffmpegReturnsSeconds(float $seconds): void
    {
        Process::fake(['*' => Process::result(output: str_repeat("\0", (int) ($seconds * 32000)))]);
    }

    private function audio(string $name = 'fragmento.webm', string $mime = 'audio/webm', int $kb = 40): UploadedFile
    {
        return UploadedFile::fake()->create($name, $kb, $mime);
    }

    private function dictate(?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->user(UserRole::MEDICO))
            ->postJson(route('interpretations.dictate'), ['audio' => $this->audio('grabacion.webm')]);
    }

    private function segment(?User $user = null, ?UploadedFile $audio = null, int $index = 0, ?string $dictation = null): TestResponse
    {
        return $this->actingAs($user ?? $this->user(UserRole::MEDICO))
            ->postJson(route('interpretations.dictate.segment'), [
                'audio' => $audio ?? $this->audio(),
                'segment' => $index,
                'dictation' => $dictation ?? (string) Str::uuid(),
            ]);
    }

    private function wallet(float $balance): void
    {
        app(AiCreditService::class)->clinicWallet()->update(['balance' => $balance, 'grace_limit' => 0]);
    }

    // ── Dictado en vivo: fragmentos ──────────────────────────────────────────────────────────────

    public function test_un_fragmento_de_chrome_se_convierte_con_ffmpeg_y_se_transcribe_en_loopback(): void
    {
        Http::fake([self::WHISPER => Http::response(['text' => ' Hallazgos. Nódulo pulmonar de ocho milímetros.'])]);

        $this->segment(index: 3)
            ->assertOk()
            ->assertExactJson(['segment' => 3, 'text' => 'Hallazgos. Nódulo pulmonar de ocho milímetros.']);

        Process::assertRan(function (PendingProcess $process) {
            $command = implode(' ', (array) $process->command);

            return str_contains($command, '-protocol_whitelist file,pipe')
                && str_contains($command, '-format_whitelist matroska,webm,mov,mp4,m4a,ogg,wav,mp3')
                && str_contains($command, '-ac 1 -ar 16000')
                && str_contains($command, '-f s16le pipe:1');
        });
        Http::assertSentCount(1);
        Http::assertSent(function (HttpRequest $request) {
            $parts = collect($request->data())->keyBy('name');

            return $request->url() === self::WHISPER
                && $parts['file']['filename'] === 'dictado.wav'
                && str_starts_with($parts['file']['contents'], 'RIFF')
                && $parts['language']['contents'] === 'es'
                && str_contains($parts['prompt']['contents'], 'radiológica');
        });
    }

    public function test_un_fragmento_de_safari_en_mp4_tambien(): void
    {
        Http::fake([self::WHISPER => Http::response(['text' => ' Sin derrame pleural.'])]);

        $this->segment(audio: $this->audio('fragmento.m4a', 'audio/mp4'))->assertOk()->assertJsonPath('text', 'Sin derrame pleural.');
    }

    public function test_un_fragmento_en_silencio_no_es_error(): void
    {
        Http::fake([self::WHISPER => Http::response(['text' => ''])]);

        $this->segment()->assertOk()->assertJsonPath('text', '');
    }

    public function test_el_fragmento_no_cobra_creditos_aunque_el_monedero_este_en_cero(): void
    {
        Http::fake([self::WHISPER => Http::response(['text' => ' Sin derrame pleural.'])]);
        $this->wallet(0);

        $this->segment()->assertOk();

        $this->assertSame(0, AiUsageLog::count());
        $this->assertSame(0, AiWalletTransaction::count());
        $this->assertSame(0.0, app(AiCreditService::class)->balance());
    }

    public function test_la_bitacora_del_fragmento_no_lleva_audio_ni_texto(): void
    {
        Http::fake([self::WHISPER => Http::response(['text' => ' Nódulo pulmonar de ocho milímetros.'])]);
        $user = $this->user(UserRole::MEDICO);
        $dictation = (string) Str::uuid();

        $this->segment($user, index: 2, dictation: $dictation)->assertOk();

        $log = AuditLog::where('action', 'DICTATION_LOCAL')->sole();
        $this->assertSame((int) $user->id, (int) $log->user_id);
        $this->assertSame('segment', $log->new_values['mode']);
        $this->assertSame($dictation, $log->new_values['dictation']);
        $this->assertSame(2, $log->new_values['segment']);
        $this->assertSame(3, (int) $log->new_values['seconds']);
        $stored = json_encode($log->new_values, JSON_UNESCAPED_UNICODE).' '.$log->description;
        foreach (['Nódulo', 'milímetros'] as $word) {
            $this->assertStringNotContainsString($word, $stored);
        }
        $this->assertArrayNotHasKey('text', $log->new_values);
    }

    public function test_si_whisper_no_responde_el_fragmento_avisa_y_no_cae_a_la_nube(): void
    {
        Http::fake([self::WHISPER => Http::failedConnection('cURL error 7: Failed to connect to 127.0.0.1 port 8178')]);

        $this->segment()
            ->assertStatus(503)
            ->assertJsonPath('error', fn ($e) => str_contains($e, 'dictado local no está disponible')
                && str_contains($e, 'no se envió a ningún servicio externo'))
            ->assertJsonMissingPath('text');

        // Una sola petición (la del servicio local): ni Gemini ni Opus de respaldo.
        Http::assertSentCount(1);
        $this->assertSame(0, AiUsageLog::count());
        $this->assertSame('unavailable', AuditLog::where('action', 'DICTATION_LOCAL_FAILED')->sole()->new_values['reason']);
    }

    public function test_si_whisper_falla_con_5xx_tambien_es_no_disponible(): void
    {
        Http::fake([self::WHISPER => Http::response('Internal Server Error', 500)]);

        $this->segment()->assertStatus(503);
    }

    public function test_un_audio_que_ffmpeg_no_lee_es_422_y_no_llega_a_whisper(): void
    {
        Process::fake(['*' => Process::result(output: '', errorOutput: 'Invalid data found when processing input', exitCode: 1)]);
        Http::fake();

        $this->segment()->assertStatus(422)->assertJsonPath('error', 'No se pudo leer el audio de la grabación.');

        Http::assertNothingSent();
        $this->assertSame('audio', AuditLog::where('action', 'DICTATION_LOCAL_FAILED')->sole()->new_values['reason']);
    }

    public function test_un_fragmento_de_mas_de_60_segundos_se_rechaza(): void
    {
        $this->ffmpegReturnsSeconds(61);
        Http::fake();

        $this->segment()->assertStatus(422)->assertJsonPath('error', 'La grabación dura más de 60 segundos.');

        Http::assertNothingSent();
    }

    public function test_un_fragmento_de_mas_de_5_mb_se_rechaza(): void
    {
        Http::fake();

        $this->segment(audio: $this->audio(kb: 5121))->assertStatus(422)->assertJsonValidationErrors('audio');

        Process::assertNothingRan();
        Http::assertNothingSent();
    }

    public function test_sin_ffmpeg_el_dictado_local_no_esta_disponible(): void
    {
        config(['services.dictation.local.ffmpeg' => '/no/existe/ffmpeg']);
        Http::fake();

        $this->segment()->assertStatus(503);

        Http::assertNothingSent();
    }

    public function test_rechaza_una_url_local_que_no_sea_de_loopback(): void
    {
        config(['services.dictation.local.url' => 'https://transcripcion.example.com']);
        Http::fake();

        $this->segment()->assertStatus(503)->assertJsonPath('error', fn ($e) => str_contains($e, 'dictado local no está disponible'));

        Http::assertNothingSent();
        Process::assertNothingRan();
    }

    public function test_solo_habla_con_loopback_nunca_con_hosts_externos(): void
    {
        Http::fake([self::WHISPER => Http::response(['text' => ' Sin derrame pleural.'])]);

        $this->segment()->assertOk();
        $this->segment(index: 1)->assertOk();
        $this->actingAs($this->user(UserRole::MEDICO))
            ->postJson(route('interpretations.dictate.structure'), ['text' => 'Sin derrame pleural.'])->assertOk();

        $hosts = collect(Http::recorded())->map(fn ($pair) => parse_url($pair[0]->url(), PHP_URL_HOST))->unique()->values();
        $this->assertSame(['127.0.0.1'], $hosts->all());
    }

    public function test_throttle_por_usuario(): void
    {
        $user = $this->user(UserRole::MEDICO);

        for ($i = 0; $i < 40; $i++) {
            $this->actingAs($user)->postJson(route('interpretations.dictate.structure'), ['text' => 'Sin cambios.'])->assertOk();
        }
        $this->actingAs($user)->postJson(route('interpretations.dictate.structure'), ['text' => 'Sin cambios.'])->assertStatus(429);
        // Otro usuario no comparte el límite.
        $this->actingAs($this->user(UserRole::MEDICO))->postJson(route('interpretations.dictate.structure'), ['text' => 'Sin cambios.'])->assertOk();
    }

    // ── Dictado en vivo: estructura al final ─────────────────────────────────────────────────────

    public function test_la_estructura_separa_el_texto_unido_de_los_fragmentos(): void
    {
        Http::fake();

        $this->actingAs($this->user(UserRole::MEDICO))
            ->postJson(route('interpretations.dictate.structure'), ['text' => trim(preg_replace('/\s+/', ' ', self::DICTADO))])
            ->assertOk()
            ->assertJsonPath('provider', 'local')
            ->assertJsonPath('structured.tecnica', 'Tomografía de tórax simple.')
            ->assertJsonPath('structured.hallazgos', "Nódulo pulmonar de ocho milímetros.\nSin derrame pleural.")
            ->assertJsonPath('structured.impresion', 'Nódulo pulmonar solitario.');

        Http::assertNothingSent();
        Process::assertNothingRan();
    }

    public function test_con_el_proveedor_de_nube_no_existen_los_endpoints_en_vivo(): void
    {
        config(['services.dictation.provider' => 'cloud']);
        Http::fake();

        $this->segment()->assertNotFound();
        $this->actingAs($this->user(UserRole::MEDICO))
            ->postJson(route('interpretations.dictate.structure'), ['text' => 'Sin cambios.'])->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_el_permiso_de_dictar_sigue_siendo_el_mismo(): void
    {
        Http::fake();
        $recepcion = $this->user(UserRole::RECEPCION);

        $this->segment($recepcion)->assertForbidden();
        $this->actingAs($recepcion)->postJson(route('interpretations.dictate.structure'), ['text' => 'x'])->assertForbidden();
        $this->dictate($recepcion)->assertForbidden();

        Http::assertNothingSent();
    }

    // ── Dictado de una sola subida (sin fragmentos) ──────────────────────────────────────────────

    public function test_una_sola_subida_transcribe_y_separa_por_comandos(): void
    {
        Http::fake([self::WHISPER => Http::response(['text' => self::DICTADO])]);

        $this->dictate()
            ->assertOk()
            ->assertJsonPath('provider', 'local')
            ->assertJsonPath('structured.tecnica', 'Tomografía de tórax simple.')
            ->assertJsonPath('structured.impresion', 'Nódulo pulmonar solitario.')
            ->assertJsonPath('structured.diagnoses', []);

        $this->assertSame(['tecnica', 'hallazgos', 'impresion'], AuditLog::where('action', 'DICTATION_LOCAL')->sole()->new_values['sections']);
    }

    public function test_una_sola_subida_sin_voz_lo_dice(): void
    {
        // Lo que Whisper inventa sobre una grabación en silencio.
        Http::fake([self::WHISPER => Http::response(['text' => ' Gracias por ver el video.'])]);

        $this->dictate()->assertStatus(422)->assertJsonPath('error', fn ($e) => str_contains($e, 'No se detectó voz'));
    }

    public function test_una_sola_subida_no_cobra_y_pasa_con_el_monedero_en_cero(): void
    {
        Http::fake([self::WHISPER => Http::response(['text' => self::DICTADO])]);
        $this->wallet(0);

        $this->dictate()->assertOk();

        $this->assertSame(0, AiUsageLog::count());
    }

    public function test_con_el_proveedor_de_nube_el_monedero_en_cero_sigue_cortando(): void
    {
        config(['services.dictation.provider' => 'cloud']);
        Http::fake();
        $this->wallet(0);

        $this->dictate()->assertStatus(402);

        Http::assertNothingSent();
    }
}

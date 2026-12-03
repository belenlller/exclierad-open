<?php

namespace Tests\Unit;

use App\Domain\Ai\Exceptions\LocalDictationAudioException;
use App\Domain\Ai\Services\LocalAudioConverter;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/** ffmpeg (simulado) → WAV 16 kHz mono 16 bits armado en memoria, sin archivos intermedios. */
class LocalAudioConverterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.dictation.local.ffmpeg' => PHP_BINARY]);
    }

    public function test_arma_un_wav_valido_con_el_pcm_de_ffmpeg(): void
    {
        $pcm = str_repeat("\x01\x00", 16000 * 2); // 2 s
        Process::fake(['*' => Process::result(output: $pcm)]);

        $out = app(LocalAudioConverter::class)->toWav('/tmp/subida-ficticia.webm', 60);

        $this->assertSame(2.0, $out['seconds']);
        $wav = $out['wav'];
        $this->assertSame(44 + strlen($pcm), strlen($wav));
        $this->assertSame('RIFF', substr($wav, 0, 4));
        $this->assertSame('WAVE', substr($wav, 8, 4));
        $fmt = unpack('vformat/vchannels/Vrate/Vbyterate/valign/vbits', substr($wav, 20, 16));
        $this->assertSame(['format' => 1, 'channels' => 1, 'rate' => 16000, 'byterate' => 32000, 'align' => 2, 'bits' => 16], $fmt);
        $this->assertSame('data', substr($wav, 36, 4));
        $this->assertSame(strlen($pcm), unpack('V', substr($wav, 40, 4))[1]);
    }

    public function test_corre_ffmpeg_sin_shell_sobre_el_archivo_subido_y_con_tope_de_duracion(): void
    {
        Process::fake(['*' => Process::result(output: str_repeat("\0", 3200))]);

        app(LocalAudioConverter::class)->toWav('/tmp/con espacios; rm -rf x.webm', 60);

        Process::assertRan(function (PendingProcess $process) {
            $command = (array) $process->command;
            $i = array_search('-i', $command, true);

            // Arreglo de argumentos (sin shell): la ruta llega intacta como un solo argumento.
            return is_array($process->command)
                && $command[$i + 1] === '/tmp/con espacios; rm -rf x.webm'
                && $command[array_search('-t', $command, true) + 1] === '61';
        });
    }

    public function test_salida_vacia_es_audio_ilegible(): void
    {
        Process::fake(['*' => Process::result(output: '')]);

        $this->expectException(LocalDictationAudioException::class);
        app(LocalAudioConverter::class)->toWav('/tmp/subida-ficticia.webm', 60);
    }
}

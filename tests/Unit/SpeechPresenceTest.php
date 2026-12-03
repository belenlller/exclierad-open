<?php

namespace Tests\Unit;

use App\Domain\Ai\Services\SpeechPresence;
use PHPUnit\Framework\TestCase;
use Tests\Feature\Concerns\SynthesizesAudio;

/**
 * ¿Hay voz? Señales sintéticas, PCM 16 bits 16 kHz mono. La calibración con voz real (voces es_MX de
 * macOS en webm/opus y m4a, con ruido y eco) está en el docblock de SpeechPresence.
 */
class SpeechPresenceTest extends TestCase
{
    use SynthesizesAudio;

    public function test_el_silencio_no_es_voz(): void
    {
        $this->assertFalse((new SpeechPresence)->analyze($this->pcm($this->silence(3)))['speech']);
    }

    public function test_un_audio_vacio_no_es_voz(): void
    {
        $this->assertFalse((new SpeechPresence)->analyze('')['speech']);
    }

    public function test_un_tono_continuo_no_es_voz(): void
    {
        $result = (new SpeechPresence)->analyze($this->pcm($this->tone(440, 4)));

        $this->assertFalse($result['speech']);
        $this->assertGreaterThan(3.5, $result['active_seconds']); // hay sonido, pero no es voz
    }

    public function test_pitidos_como_los_del_microfono_falso_de_chrome_no_son_voz(): void
    {
        $this->assertFalse((new SpeechPresence)->analyze($this->pcm($this->beeps(4)))['speech']);
    }

    public function test_ruido_blanco_no_es_voz(): void
    {
        $this->assertFalse((new SpeechPresence)->analyze($this->pcm($this->whiteNoise(3)))['speech']);
    }

    public function test_algo_parecido_a_la_voz_si_pasa(): void
    {
        $result = (new SpeechPresence)->analyze($this->pcm($this->speechLike(3)));

        $this->assertTrue($result['speech'], json_encode($result));
    }

    public function test_voz_despues_de_un_silencio_largo_si_pasa(): void
    {
        $samples = [...$this->silence(5), ...$this->speechLike(1)];

        $this->assertTrue((new SpeechPresence)->analyze($this->pcm($samples))['speech']);
    }
}

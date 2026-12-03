<?php

namespace Tests\Unit;

use App\Domain\Ai\Services\DictationVoiceCommands;
use Tests\TestCase;

/**
 * Estructura sin nube del dictado local. Los textos de entrada son salidas REALES de whisper.cpp
 * (large-v3-turbo) sobre audios ficticios generados con `say -v Paulina` el 2026-10-23.
 */
class DictationVoiceCommandsTest extends TestCase
{
    private function parse(string $raw): array
    {
        $commands = new DictationVoiceCommands;

        return $commands->structure($commands->clean($raw));
    }

    public function test_separa_por_comandos_de_seccion_y_aplica_los_de_formato(): void
    {
        $s = $this->parse(" Técnica. Resonancia magnética de columna lumbar en secuencias T1, T2 y STIR. Hallazgos. "
            ."Discopatía degenerativa en L4, L5 que contacta el saco dural. Punto y aparte. Los cuerpos vertebrales "
            ."conservan su altura. Nueva línea. El cono medular termina a nivel de L1. Impresión diagnóstica. "
            ."Protrusión discal L4, L5.\n Sin compromiso radicular.\n");

        $this->assertSame('Resonancia magnética de columna lumbar en secuencias T1, T2 y STIR.', $s['tecnica']);
        $this->assertSame(
            "Discopatía degenerativa en L4, L5 que contacta el saco dural.\nLos cuerpos vertebrales conservan su altura.\n"
            .'El cono medular termina a nivel de L1.',
            $s['hallazgos'],
        );
        $this->assertSame('Protrusión discal L4, L5. Sin compromiso radicular.', $s['impresion']);
        $this->assertFalse($s['tecnica_sugerida'] || $s['hallazgos_sugerida'] || $s['impresion_sugerida']);
        $this->assertSame([], $s['diagnoses']);
    }

    public function test_reconoce_los_comandos_aunque_whisper_los_puntue_con_comas(): void
    {
        // Con VAD, Whisper pega las pausas con comas: «…axiales, hallazgos, discopatía…».
        $s = $this->parse(' Técnica, resonancia magnética en cortes sagitales y axiales, hallazgos, discopatía '
            .'degenerativa. Punto y aparte, los cuerpos vertebrales conservan su altura. Nueva línea, el cono medular '
            .'es normal. Impresión diagnóstica.'."\n".' Protrusión discal L4, L5, sin compromiso radicular.');

        $this->assertSame('Resonancia magnética en cortes sagitales y axiales.', $s['tecnica']);
        $this->assertSame("Discopatía degenerativa.\nLos cuerpos vertebrales conservan su altura.\nEl cono medular es normal.", $s['hallazgos']);
        $this->assertSame('Protrusión discal L4, L5, sin compromiso radicular.', $s['impresion']);
    }

    public function test_sin_comandos_todo_va_a_hallazgos(): void
    {
        $s = $this->parse(" Hígado de forma, tamaño y ecogenicidad normales.\n Vesícula biliar de paredes delgadas.\n");

        $this->assertSame('', $s['tecnica']);
        $this->assertSame('Hígado de forma, tamaño y ecogenicidad normales. Vesícula biliar de paredes delgadas.', $s['hallazgos']);
        $this->assertSame('', $s['impresion']);
    }

    public function test_una_palabra_de_seccion_a_media_frase_no_parte_el_texto(): void
    {
        $s = $this->parse('Secuencias con técnica de supresión grasa. La impresión de la placa es buena. Técnica de Dixon sin artefactos.');

        $this->assertSame('', $s['tecnica']);
        $this->assertSame('', $s['impresion']);
        $this->assertSame('Secuencias con técnica de supresión grasa. La impresión de la placa es buena. Técnica de Dixon sin artefactos.', $s['hallazgos']);
    }

    public function test_conclusion_y_diagnostico_van_a_impresion_y_lo_previo_a_hallazgos(): void
    {
        $s = $this->parse('Estudio comparativo con el previo. Conclusión: nódulo estable. Diagnóstico: sin cambios');

        $this->assertSame('Estudio comparativo con el previo.', $s['hallazgos']);
        $this->assertSame("Nódulo estable.\nSin cambios.", $s['impresion']);
    }

    public function test_comando_sin_puntuacion_seguido_de_mayuscula(): void
    {
        $s = $this->parse('Técnica Se realizó tomografía simple. Hallazgos: sin alteraciones.');

        $this->assertSame('Se realizó tomografía simple.', $s['tecnica']);
        $this->assertSame('Sin alteraciones.', $s['hallazgos']);
    }

    public function test_punto_y_aparte_a_medias_y_punto_y_seguido(): void
    {
        // A veces Whisper escribe el «punto» y deja «. Y aparte,».
        $s = $this->parse('Hallazgos. Discopatía L4 L5. Y aparte, los cuerpos vertebrales conservan su altura punto y seguido sin edema.');

        $this->assertSame("Discopatía L4 L5.\nLos cuerpos vertebrales conservan su altura. Sin edema.", $s['hallazgos']);
    }

    public function test_quita_marcas_de_no_voz_y_alucinaciones_sobre_silencio(): void
    {
        $commands = new DictationVoiceCommands;

        $this->assertSame('', $commands->clean(' Gracias por ver el video.'));
        $this->assertSame('', $commands->clean(" Gracias.\n"));
        $this->assertSame('', $commands->clean('[BLANK_AUDIO]'));
        $this->assertSame('Sin compromiso radicular.', $commands->clean(" Sin compromiso radicular.\n Gracias.\n"));
        // A media frase no se toca.
        $this->assertSame('Gracias a la técnica, sin artefactos.', $commands->clean('Gracias a la técnica, sin artefactos.'));
    }

    public function test_corrige_errores_de_whisper_que_no_tienen_sentido_en_un_reporte(): void
    {
        $commands = new DictationVoiceCommands;

        $this->assertSame('Secuencias T1 y T2 con supresión grasa.', $commands->clean(' Secuencias T1 y T2 con su presión grasa.'));
        // Los homófonos reales no se tocan: los revisa el médico.
        $this->assertSame('El vaso es de calibre normal.', $commands->clean('El vaso es de calibre normal.'));
    }
}

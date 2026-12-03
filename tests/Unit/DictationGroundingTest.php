<?php

namespace Tests\Unit;

use App\Domain\Ai\Services\DictationGrounding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Lo que la IA devuelve del dictado tiene que estar en lo dictado. Textos ficticios.
 */
class DictationGroundingTest extends TestCase
{
    private DictationGrounding $grounding;

    protected function setUp(): void
    {
        parent::setUp();
        $this->grounding = new DictationGrounding;
    }

    public static function sinDictado(): array
    {
        return [
            'vacía' => [''],
            'solo espacios' => ["  \n "],
            'marcador del transcriptor' => ['SIN_DICTADO'],
            'marcador con punto' => ['SIN_DICTADO.'],
            'marca de no-voz' => ['[Tono continuo]'],
            'marca entre paréntesis' => ['(silencio)'],
            'muletillas' => ['Eh... mmm... este, bueno.'],
            'alucinación clásica' => ['Gracias por ver el video.'],
            'prueba de micrófono' => ['Probando, probando, uno, dos, tres.'],
            'nombre del sonido' => ['Tono.'],
            'ruido de fondo' => ['Ruido de fondo.'],
            'el modelo describe el audio' => ['El audio solo contiene un tono continuo.'],
            'el modelo dice que no hay voz' => ['No se detecta ninguna voz en la grabación.'],
            'en inglés' => ['Sorry, there is no speech in this audio.'],
        ];
    }

    #[DataProvider('sinDictado')]
    public function test_no_es_dictado(string $transcription): void
    {
        $this->assertFalse($this->grounding->hasDictation($transcription));
    }

    public static function conDictado(): array
    {
        return [
            'dictado completo' => ['Técnica: proyecciones craneocaudal y oblicua. Hallazgos: patrón denso. Impresión: BI-RADS 1.'],
            'una palabra clínica' => ['Normal.'],
            'negación con objeto clínico' => ['No se observan masas ni microcalcificaciones.'],
            'nódulo con medida' => ['Nódulo de ocho milímetros en mama derecha.'],
            'el habla es clínica' => ['Paciente sin antecedentes, con alteración del habla. Hallazgos: sin lesiones.'],
            'dictado largo que menciona la voz' => ['Hallazgos: '.str_repeat('parénquima cerebral de morfología normal, ', 6)
                .'sin lesiones en el área relacionada con la voz y las palabras.'],
        ];
    }

    #[DataProvider('conDictado')]
    public function test_si_es_dictado(string $transcription): void
    {
        $this->assertTrue($this->grounding->hasDictation($transcription));
    }

    public function test_un_informe_inventado_sobre_nada_se_descarta_completo(): void
    {
        $out = $this->grounding->ground([
            'tecnica' => 'Estudio de tomografía computada de tórax simple.',
            'hallazgos' => 'Sin hallazgos patológicos.',
            'impresion' => 'Estudio normal.',
            'diagnosticos' => [['termino' => 'Examen radiológico', 'codigo_cie' => 'Z01.6']],
        ], '');

        $this->assertSame('', $out['tecnica']);
        $this->assertSame('', $out['hallazgos']);
        $this->assertSame('', $out['impresion']);
        $this->assertSame([], $out['diagnosticos']);
        $this->assertSame(4, $out['omitted']);
    }

    public function test_un_dictado_parcial_no_gana_conclusion_ni_tecnica(): void
    {
        $dictado = 'Hallazgos. Nódulo de ocho milímetros en el cuadrante superior externo de la mama derecha, de bordes circunscritos.';

        $out = $this->grounding->ground([
            'tecnica' => 'Mastografía bilateral digital en proyecciones craneocaudal y oblicua mediolateral.',
            'hallazgos' => 'Nódulo de 8 mm en el cuadrante superior externo de la mama derecha, de bordes circunscritos.',
            'impresion' => 'BI-RADS 3, probablemente benigno. Se sugiere control en seis meses.',
            'diagnosticos' => [['termino' => 'Nódulo mamario probablemente benigno', 'codigo_cie' => 'N63']],
        ], $dictado);

        $this->assertSame('', $out['tecnica']);
        $this->assertSame('Nódulo de 8 mm en el cuadrante superior externo de la mama derecha, de bordes circunscritos.', $out['hallazgos']);
        $this->assertSame('', $out['impresion']);
        $this->assertSame([], $out['diagnosticos']);
        $this->assertSame(4, $out['omitted']); // técnica, dos oraciones de impresión y el diagnóstico
    }

    public function test_una_oracion_agregada_se_quita_y_lo_dictado_queda(): void
    {
        $dictado = 'Hallazgos: patrón glandular heterogéneamente denso. No se observan masas.';

        $out = $this->grounding->ground([
            'tecnica' => '',
            'hallazgos' => "Patrón glandular heterogéneamente denso. No se observan masas.\nNo se observan microcalcificaciones sospechosas.",
            'impresion' => '',
            'diagnosticos' => [],
        ], $dictado);

        $this->assertSame('Patrón glandular heterogéneamente denso. No se observan masas.', $out['hallazgos']);
        $this->assertSame(1, $out['omitted']);
    }

    public function test_invertir_una_negacion_no_pasa_aunque_las_palabras_esten_en_otra_parte(): void
    {
        $dictado = 'Hallazgos: sin masas pulmonares. Con derrame pleural derecho.';

        $out = $this->grounding->ground([
            'tecnica' => '', 'impresion' => '', 'diagnosticos' => [],
            'hallazgos' => 'Sin derrame pleural derecho.',
        ], $dictado);

        $this->assertSame('', $out['hallazgos']);
        $this->assertSame(1, $out['omitted']);
    }

    public function test_el_camino_normal_queda_intacto(): void
    {
        $dictado = 'Técnica: se realizaron proyecciones craneocaudal y oblicua mediolateral de ambas mamas. '
            .'Hallazgos: patrón glandular heterogéneamente denso. No se observan masas ni microcalcificaciones sospechosas. '
            .'Impresión diagnóstica: BI-RADS uno, negativo. Diagnóstico: mamas heterogéneamente densas.';

        $out = $this->grounding->ground([
            'tecnica' => 'Se realizaron proyecciones craneocaudal y oblicua mediolateral de ambas mamas.',
            'hallazgos' => 'Patrón glandular heterogéneamente denso. No se observan masas ni microcalcificaciones sospechosas.',
            'impresion' => 'BI-RADS 1, negativo.',
            'diagnosticos' => [['termino' => 'Mamas heterogéneamente densas', 'codigo_cie' => '']],
        ], $dictado);

        $this->assertSame('Se realizaron proyecciones craneocaudal y oblicua mediolateral de ambas mamas.', $out['tecnica']);
        $this->assertSame('Patrón glandular heterogéneamente denso. No se observan masas ni microcalcificaciones sospechosas.', $out['hallazgos']);
        $this->assertSame('BI-RADS 1, negativo.', $out['impresion']);
        $this->assertSame([['termino' => 'Mamas heterogéneamente densas', 'codigo_cie' => '']], $out['diagnosticos']);
        $this->assertSame(0, $out['omitted']);
    }

    public function test_el_codigo_cie_solo_si_se_dicto(): void
    {
        $dictado = 'Diagnóstico: quiste simple de mama izquierda, código N60.0. Diagnóstico: mastalgia.';

        $out = $this->grounding->ground([
            'tecnica' => '', 'hallazgos' => '', 'impresion' => '',
            'diagnosticos' => [
                ['termino' => 'Quiste simple de mama izquierda', 'codigo_cie' => 'N60.0'],
                ['termino' => 'Mastalgia', 'codigo_cie' => 'N64.4'],
            ],
        ], $dictado);

        $this->assertSame([
            ['termino' => 'Quiste simple de mama izquierda', 'codigo_cie' => 'N60.0'],
            ['termino' => 'Mastalgia', 'codigo_cie' => ''],
        ], $out['diagnosticos']);
    }

    public function test_tokens_normaliza_forma_y_no_contenido(): void
    {
        $this->assertSame(['birads', '2', '8', 'mm', 'c509', '35', 'cm'], $this->grounding->tokens('BI-RADS dos, ocho milímetros, C50.9, 3,5 centímetros'));
    }
}

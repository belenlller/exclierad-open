<?php

namespace App\Domain\Ai\Services;

/**
 * Estructura SIN NUBE del dictado local: separa el texto que devuelve Whisper en Técnica / Hallazgos /
 * Impresión según los COMANDOS DE VOZ que dice el radiólogo, y aplica los de formato. No infiere nada:
 * lo que no va precedido de un comando cae en Hallazgos y el radiólogo lo acomoda en la vista previa.
 *
 * Comandos de sección (al inicio del dictado o tras un signo de puntuación, y seguidos de puntuación):
 *   «técnica…» · «hallazgos…» / «descripción…» · «impresión diagnóstica…» / «impresión…» /
 *   «conclusión…» / «diagnóstico…»
 * Comandos de formato: «punto y aparte» / «nuevo párrafo», «nueva línea» / «nuevo renglón»,
 *   «punto y seguido».
 *
 * Más adelante se puede sustituir structure() por un LLM local (p. ej. llama.cpp en 127.0.0.1) que
 * devuelva el mismo arreglo; el contrato con el front no cambia.
 */
class DictationVoiceCommands
{
    /** Marcadores de sección → campo del formulario. El orden importa (lo más largo primero). */
    private const SECTION_PATTERNS = [
        'tecnica' => 't[eé]cnica(?:\s+(?:empleada|utilizada|del\s+estudio))?',
        'hallazgos' => 'hallazgos?|descripci[oó]n',
        'impresion' => 'impresi[oó]n(?:\s+diagn[oó]stica)?|conclusi[oó]n(?:es)?|diagn[oó]sticos?',
    ];

    /**
     * Frases que Whisper inventa sobre silencio o ruido de fondo (clásicas en español). Solo se quitan
     * cuando son una oración completa al final del texto; nunca a media frase.
     */
    private const HALLUCINATIONS = '(?:gracias\s+por\s+ver(?:\s+el\s+video)?|gracias|subt[ií]tulos\s+(?:realizados\s+)?por\s+la\s+comunidad\s+de\s+amara\.org|suscr[ií]bete(?:\s+al\s+canal)?)';

    /**
     * Errores de Whisper que nunca tienen sentido en un reporte y se corrigen sin ambigüedad (medidos con
     * large-v3-turbo). Homófonos como «vaso»/«bazo» NO van aquí: los dos existen y los revisa el médico.
     */
    private const CORRECTIONS = [
        '/(?<!\pL)su\s+presi[oó]n\s+grasa(?!\pL)/iu' => 'supresión grasa',
    ];

    /** Limpia la salida cruda de Whisper: cortes de segmento, marcas de no-voz y alucinaciones al final. */
    public function clean(string $raw): string
    {
        // Marcas de no-voz: [BLANK_AUDIO], [Música], (risas)…
        $text = preg_replace('/\[[^\]]*\]|\((?:m[uú]sica|risas|aplausos|silencio|ruido)[^)]*\)/iu', ' ', $raw);
        // Whisper corta por segmentos (pausas), no por párrafos: los saltos de línea no significan nada.
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        $text = preg_replace(array_keys(self::CORRECTIONS), array_values(self::CORRECTIONS), $text);

        do {
            $before = $text;
            $text = trim(preg_replace('/(?:^|(?<=[.!?]))\s*¡?'.self::HALLUCINATIONS.'[.!]*\s*$/iu', '', $text));
        } while ($text !== $before && $text !== '');

        return $text;
    }

    /**
     * @return array{tecnica:string,tecnica_sugerida:bool,hallazgos:string,hallazgos_sugerida:bool,
     *               impresion:string,impresion_sugerida:bool,diagnoses:array}
     */
    public function structure(string $text): array
    {
        $text = $this->applyFormatting($text);

        $sections = ['tecnica' => [], 'hallazgos' => [], 'impresion' => []];
        $alternatives = [];
        foreach (self::SECTION_PATTERNS as $field => $pattern) {
            $alternatives[] = "(?<{$field}>{$pattern})";
        }
        // Al inicio o tras puntuación; seguido de puntuación, fin de línea o una palabra en mayúscula
        // («Técnica Se realizó…»). Así «con técnica de supresión grasa» no parte el texto. La mayúscula
        // se mira sin /i: con /i, PCRE2 trata \p{Lu} sin distinguir mayúsculas.
        $marker = '/(?:^|(?<=[.!?:;,\n]))[ \t]*(?:'.implode('|', $alternatives).')'
            .'(?:[ \t]*[:.,;]+|[ \t]*(?=\n|$)|(?-i:(?=[ \t]+\p{Lu})))/iu';

        preg_match_all($marker, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);

        // Lo dictado antes del primer comando (o todo, si no hubo comandos) va a Hallazgos.
        $cursor = 0;
        $current = 'hallazgos';
        foreach ($matches as $match) {
            $sections[$current][] = substr($text, $cursor, $match[0][1] - $cursor);
            $current = $this->fieldOf($match);
            $cursor = $match[0][1] + strlen($match[0][0]);
        }
        $sections[$current][] = substr($text, $cursor);

        $out = [];
        foreach ($sections as $field => $chunks) {
            $chunks = array_filter(array_map(fn ($c) => $this->tidy($c), $chunks), fn ($c) => $c !== '');
            $out[$field] = implode("\n", $chunks);
            // Nada lo propone la máquina: todo lo dictó el médico (contrato del front con la nube).
            $out[$field.'_sugerida'] = false;
        }
        $out['diagnoses'] = [];

        return $out;
    }

    /** «punto y aparte», «nueva línea», «punto y seguido» → puntuación y saltos de línea. */
    private function applyFormatting(string $text): string
    {
        $word = fn (string $w) => '(?<!\pL)'.$w.'(?!\pL)';
        $rules = [
            // A veces Whisper ya escribió el «punto» y deja «. Y aparte,».
            '/(?<=\.)\s*'.$word('y\s+aparte').'[\s,;:.]*/iu' => "\n",
            '/[\s,;:.]*'.$word('(?:punto\s+y\s+aparte|nuevo\s+p[aá]rrafo)').'[\s,;:.]*/iu' => ".\n",
            '/[\s,;:]*'.$word('(?:nueva\s+l[ií]nea|nuevo\s+rengl[oó]n)').'[\s,;:.]*/iu' => "\n",
        ];
        foreach ($rules as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text);
        }
        // «punto y seguido»: la oración siguiente empieza con mayúscula.
        $text = preg_replace_callback(
            '/[\s,;:.]*'.$word('punto\s+y\s+seguido').'[\s,;:.]*(\pL?)/iu',
            fn ($m) => '. '.mb_strtoupper($m[1]),
            $text,
        );

        return preg_replace('/([.!?])\.+/u', '$1', $text);
    }

    private function fieldOf(array $match): string
    {
        foreach (array_keys(self::SECTION_PATTERNS) as $field) {
            if (($match[$field][0] ?? null) !== null) {
                return $field;
            }
        }

        return 'hallazgos';
    }

    /** Recorta la puntuación que dejó el comando, cierra con punto y pone mayúscula al inicio de cada línea. */
    private function tidy(string $chunk): string
    {
        $chunk = preg_replace('/[ \t]*\n[ \t]*/u', "\n", $chunk);
        $chunk = preg_replace('/^[\s,.;:]+|[\s,;:]+$/u', '', $chunk);
        if ($chunk === '') {
            return '';
        }
        if (! preg_match('/[.!?)»"]$/u', $chunk)) {
            $chunk .= '.';
        }

        return preg_replace_callback('/(^|\n)(\pL)/u', fn ($m) => $m[1].mb_strtoupper($m[2]), $chunk);
    }
}

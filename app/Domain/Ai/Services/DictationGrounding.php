<?php

namespace App\Domain\Ai\Services;

/**
 * Lo que la IA devuelve del dictado tiene que estar en lo que el médico dijo.
 *
 *  - hasDictation(): la transcripción trae palabras dictadas, no vacío, marcas de no-voz, muletillas ni
 *    un mensaje del modelo que describe el audio («el audio solo contiene un tono»).
 *  - ground(): de cada sección (técnica, hallazgos, impresión) quedan solo las oraciones que aparecen,
 *    en orden y casi palabra por palabra, en la transcripción; de los diagnósticos, los que el médico
 *    nombró; de los códigos CIE, los que dictó. Lo demás se descarta y se cuenta.
 *
 * Se compara texto normalizado (minúsculas, sin acentos, «BI-RADS» = «birads», «ocho» = «8»,
 * «milímetros» = «mm») para no castigar diferencias de forma.
 */
final class DictationGrounding
{
    /** Lo que el transcriptor responde cuando no hay voz (RadiologyDictationService). */
    public const NO_SPEECH_MARKER = 'SIN_DICTADO';

    /** Parte mínima de las palabras de una oración que debe estar, en orden y seguida, en lo dictado. */
    public const MIN_SENTENCE_MATCH = 0.8;

    /** Parte mínima de las palabras con contenido de un diagnóstico que debe estar en lo dictado. */
    public const MIN_TERM_MATCH = 0.8;

    /** No cuentan como dictado: muletillas, saludos, pruebas de micrófono y nombres de sonidos. */
    private const FILLERS = [
        'eh', 'ehm', 'em', 'emm', 'mm', 'mmm', 'hm', 'hmm', 'ah', 'oh', 'uh', 'um', 'aja', 'este', 'esto', 'pues',
        'bueno', 'okey', 'okay', 'vale', 'gracias', 'hola', 'probando', 'prueba', 'bip', 'beep', 'pip', 'piii',
        'tono', 'tonos', 'pitido', 'pitidos', 'ruido', 'silencio', 'musica', 'sonido', 'suscribete', 'subtitulos',
        'video', 'canal', 'amara',
    ];

    /** Palabras sin contenido clínico (solo para contar si hubo dictado; la comparación sí las usa). */
    private const STOPWORDS = [
        'con', 'sin', 'por', 'para', 'que', 'los', 'las', 'del', 'unos', 'unas', 'como', 'mas', 'muy', 'estos',
        'estas', 'esta', 'ese', 'esa', 'esos', 'esas', 'son', 'sus', 'hay', 'entre', 'sobre', 'desde', 'hasta',
        'pero', 'porque', 'cual', 'donde', 'cuando', 'tambien', 'the', 'and',
    ];

    private const NUMBER_WORDS = [
        'cero' => '0', 'uno' => '1', 'una' => '1', 'dos' => '2', 'tres' => '3', 'cuatro' => '4', 'cinco' => '5',
        'seis' => '6', 'siete' => '7', 'ocho' => '8', 'nueve' => '9', 'diez' => '10', 'once' => '11',
        'doce' => '12', 'trece' => '13', 'catorce' => '14', 'quince' => '15', 'dieciseis' => '16',
        'diecisiete' => '17', 'dieciocho' => '18', 'diecinueve' => '19', 'veinte' => '20', 'treinta' => '30',
        'cuarenta' => '40', 'cincuenta' => '50', 'sesenta' => '60', 'setenta' => '70', 'ochenta' => '80',
        'noventa' => '90', 'cien' => '100',
        'milimetro' => 'mm', 'milimetros' => 'mm', 'centimetro' => 'cm', 'centimetros' => 'cm',
    ];

    /**
     * Mensajes del modelo que describen el audio en vez de transcribirlo. Se aplican al texto normalizado
     * (palabras separadas por un espacio, sin acentos) y solo si es corto (META_MAX_TOKENS): un dictado
     * real largo no se descarta por una frase. «no se observan masas» no entra: el objeto tiene que ser la
     * voz o el dictado. «habla» no está a propósito: «sin antecedentes, con alteración del habla» es clínico.
     */
    private const META_MAX_TOKENS = 30;

    private const META_PATTERNS = [
        '/\b(?:no|sin|ninguna?|ningun)\b(?: \S+){0,6} (?:voz|voces|dictado|palabras|dialogo|discurso)\b/',
        '/\b(?:audio|grabacion)\b(?: \S+){0,8} (?:vacio|vacia|silencio|tono|tonos|pitido|pitidos|ruido|musica|estatica|inaudible|ininteligible)\b/',
        '/^(?:\S+ ){0,3}(?:tono|tonos|pitido|pitidos|silencio|ruido|musica|estatica|inaudible|ininteligible|sonido)(?: \S+){0,4}$/',
        // Alucinaciones clásicas sobre silencio, cuando son TODO el texto.
        '/^(?:\S+ ){0,2}(?:gracias por ver|suscribete|subtitulos (?:realizados )?por)(?: \S+){0,8}$/',
        '/\b(?:no speech|no voice|silence|inaudible|sorry|unable to|cannot transcribe|can t transcribe)\b/',
    ];

    public function hasDictation(string $transcription): bool
    {
        if (preg_match('/SIN[\s_-]?DICTADO/iu', $transcription)) {
            return false;
        }

        // Marcas de no-voz que algunos transcriptores escriben: [tono], (silencio), *ruido*…
        $text = preg_replace('/\[[^\]]*\]|\([^)]*\)|\{[^}]*\}|<[^>]*>|\*[^*]*\*/u', ' ', $transcription);
        $tokens = $this->tokens($text);
        if ($tokens === []) {
            return false;
        }

        if (count($tokens) <= self::META_MAX_TOKENS) {
            $normalized = implode(' ', $tokens);
            foreach (self::META_PATTERNS as $pattern) {
                if (preg_match($pattern, $normalized)) {
                    return false;
                }
            }
        }

        foreach ($tokens as $token) {
            if (preg_match('/^\pL{3,}$/u', $token) && ! in_array($token, self::FILLERS, true) && ! in_array($token, self::STOPWORDS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array  $data  salida del modelo: tecnica, hallazgos, impresion, diagnosticos[{termino, codigo_cie}]
     * @return array{tecnica:string,hallazgos:string,impresion:string,diagnosticos:list<array{termino:string,codigo_cie:string}>,omitted:int}
     */
    public function ground(array $data, string $transcription): array
    {
        $hay = $this->tokens($transcription);
        $haySet = array_flip($hay);
        $omitted = 0;
        $out = [];

        foreach (['tecnica', 'hallazgos', 'impresion'] as $field) {
            [$out[$field], $dropped] = $this->groundSection(is_string($data[$field] ?? null) ? $data[$field] : '', $hay);
            $omitted += $dropped;
        }

        $out['diagnosticos'] = [];
        foreach (is_array($data['diagnosticos'] ?? null) ? $data['diagnosticos'] : [] as $diagnosis) {
            $term = trim((string) (is_array($diagnosis) ? ($diagnosis['termino'] ?? '') : ''));
            if ($term === '') {
                continue;
            }
            if (! $this->termIsDictated($term, $haySet)) {
                $omitted++;

                continue;
            }
            // El código solo si el médico lo dictó; si no, se busca por el término en el catálogo.
            $code = trim((string) ($diagnosis['codigo_cie'] ?? ''));
            $codeTokens = $this->tokens($code);
            $codeDictated = $codeTokens !== [] && $this->alignedMatches($codeTokens, $hay) === count($codeTokens);
            $out['diagnosticos'][] = ['termino' => $term, 'codigo_cie' => $codeDictated ? $code : ''];
        }
        $out['omitted'] = $omitted;

        return $out;
    }

    /**
     * Conserva las oraciones de la sección que están en lo dictado.
     *
     * @return array{0:string,1:int} texto que queda y oraciones descartadas
     */
    private function groundSection(string $section, array $hay): array
    {
        $keptLines = [];
        $dropped = 0;
        foreach (preg_split('/\R/u', trim($section)) as $line) {
            $kept = [];
            foreach (preg_split('/(?<=[.;!?])\s+/u', trim($line)) as $sentence) {
                $needle = $this->tokens($sentence);
                if ($needle === []) {
                    continue; // solo puntuación
                }
                if ($hay !== [] && $this->alignedMatches($needle, $hay) / count($needle) >= self::MIN_SENTENCE_MATCH) {
                    $kept[] = trim($sentence);
                } else {
                    $dropped++;
                }
            }
            if ($kept !== []) {
                $keptLines[] = implode(' ', $kept);
            }
        }

        return [implode("\n", $keptLines), $dropped];
    }

    private function termIsDictated(string $term, array $haySet): bool
    {
        $content = array_values(array_filter(
            $this->tokens($term),
            fn (string $t) => preg_match('/^\pN+$/u', $t) || (mb_strlen($t) >= 3 && ! in_array($t, self::STOPWORDS, true)),
        ));
        if ($content === []) {
            return false;
        }
        $present = count(array_filter($content, fn (string $t) => isset($haySet[$t])));

        return $present / count($content) >= self::MIN_TERM_MATCH;
    }

    /**
     * Palabras de la aguja que casan con un tramo de la transcripción, en orden (alineación local:
     * acierto +2; palabra cambiada, de más o de menos −2). Así «sin derrame pleural» no casa con
     * «con derrame pleural» aunque «sin» aparezca en otra parte del dictado.
     */
    private function alignedMatches(array $needle, array $hay): int
    {
        $m = count($hay);
        $previousScore = array_fill(0, $m + 1, 0);
        $previousMatches = array_fill(0, $m + 1, 0);
        $bestScore = 0;
        $bestMatches = 0;

        foreach ($needle as $word) {
            $score = [0];
            $matches = [0];
            for ($j = 1; $j <= $m; $j++) {
                $same = $word === $hay[$j - 1];
                $candidates = [
                    [$previousScore[$j - 1] + ($same ? 2 : -2), $previousMatches[$j - 1] + ($same ? 1 : 0)],
                    [$previousScore[$j] - 2, $previousMatches[$j]], // palabra de la aguja sin pareja
                    [$score[$j - 1] - 2, $matches[$j - 1]],         // palabra de la transcripción saltada
                ];
                $cellScore = 0;
                $cellMatches = 0;
                foreach ($candidates as [$s, $k]) {
                    if ($s > $cellScore || ($s === $cellScore && $s > 0 && $k > $cellMatches)) {
                        $cellScore = $s;
                        $cellMatches = $k;
                    }
                }
                $score[$j] = $cellScore;
                $matches[$j] = $cellMatches;
                if ($cellScore > $bestScore || ($cellScore === $bestScore && $cellMatches > $bestMatches)) {
                    $bestScore = $cellScore;
                    $bestMatches = $cellMatches;
                }
            }
            $previousScore = $score;
            $previousMatches = $matches;
        }

        return $bestMatches;
    }

    /** @return list<string> */
    public function tokens(string $text): array
    {
        $text = mb_strtolower($text, 'UTF-8');
        $text = strtr($text, [
            'á' => 'a', 'à' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ë' => 'e', 'í' => 'i', 'ì' => 'i',
            'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'ñ' => 'n',
        ]);
        // Siglas y códigos con guion («BI-RADS», «T1-T2») y decimales («3.5», «3,5», «C50.9»).
        $text = preg_replace('/(?<=[\pL\pN])-(?=[\pL\pN])/u', '', $text);
        $text = preg_replace('/(?<=\pN)[.,](?=\pN)/u', '', $text);

        $tokens = [];
        foreach (preg_split('/[^\pL\pN]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) as $token) {
            $tokens[] = self::NUMBER_WORDS[$token] ?? $token;
        }

        return $tokens;
    }
}

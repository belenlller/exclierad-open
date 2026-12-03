<?php

namespace App\Support;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;

/**
 * Texto de una interpretación para pantalla y PDF.
 *
 * Un reporte puede traer marcado HTML (de un editor enriquecido o de otro sistema): negritas,
 * listas, párrafos y tablas, pero también lo que se pegaba de Word (estilos, `<font>`, `<o:p>`).
 * Ese HTML NUNCA se imprime crudo: se reconstruye con lista blanca (etiquetas y atributos
 * permitidos, todo lo demás fuera) desde el árbol del parser HTML5 de PHP. Se descartan con
 * todo su contenido los scripts, estilos, iframes, objetos y formularios; las etiquetas
 * desconocidas se quitan y se conserva su texto. No quedan atributos libres: solo `colspan`,
 * `rowspan`, `start` y una alineación que se reescribe desde un valor fijo.
 *
 * Lo que ya existe en la base no se toca (NOM-004): el saneado ocurre al mostrar.
 */
final class ReportHtml
{
    /** Etiquetas que se conservan; las de la izquierda se reescriben como las de la derecha. */
    private const TAGS = [
        'p' => 'p', 'div' => 'div', 'br' => 'br', 'hr' => 'hr', 'blockquote' => 'blockquote', 'pre' => 'pre',
        'h1' => 'h1', 'h2' => 'h2', 'h3' => 'h3', 'h4' => 'h4', 'h5' => 'h5', 'h6' => 'h6',
        'strong' => 'strong', 'b' => 'strong', 'em' => 'em', 'i' => 'em', 'u' => 'u', 'ins' => 'u',
        's' => 's', 'strike' => 's', 'del' => 's', 'sub' => 'sub', 'sup' => 'sup',
        'ul' => 'ul', 'ol' => 'ol', 'li' => 'li',
        'table' => 'table', 'caption' => 'caption', 'thead' => 'thead', 'tbody' => 'tbody', 'tfoot' => 'tfoot',
        'tr' => 'tr', 'th' => 'th', 'td' => 'td',
        'center' => 'div',
    ];

    /** Se eliminan con todo su contenido. */
    private const DROP = [
        'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'noscript', 'noembed',
        'template', 'svg', 'math', 'form', 'input', 'button', 'select', 'option', 'optgroup', 'textarea',
        'link', 'meta', 'base', 'title', 'head', 'audio', 'video', 'source', 'track', 'canvas', 'picture',
        'map', 'area', 'dialog', 'xml',
    ];

    private const VOID = ['br', 'hr'];

    /** Bloques que aceptan alineación. */
    private const ALIGNABLE = ['p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'th', 'td', 'blockquote'];

    /** Anidamiento máximo: más hondo, solo se conserva el texto. */
    private const MAX_DEPTH = 40;

    /** ¿El texto trae marcado HTML o es texto llano del editor actual? */
    public static function isHtml(?string $text): bool
    {
        return $text !== null && preg_match('/<\/?[a-z][a-z0-9:]*[\s>\/]|&(?:[a-z]+|#\d+|#x[0-9a-f]+);/i', $text) === 1;
    }

    /** Cuerpo listo para imprimir: HTML saneado, o el texto llano escapado con sus saltos de línea. */
    public static function render(?string $text): string
    {
        $text = (string) $text;

        return self::isHtml($text) ? self::sanitize($text) : nl2br(e($text), false);
    }

    /** Reconstruye el HTML con la lista blanca. La salida siempre es UTF-8 y bien formada. */
    public static function sanitize(string $html): string
    {
        return trim(self::children(self::body($html), 0));
    }

    /**
     * El reporte en texto llano, para precargar el editor cuando se corrige (la corrección es una
     * versión nueva; la original queda intacta). Párrafos separados por una línea en blanco,
     * viñetas «•», listas numeradas y celdas separadas con « | ».
     */
    public static function toPlainText(string $html): string
    {
        $text = self::plain(self::body(self::sanitize($html)), false);
        $text = str_replace("\u{00A0}", ' ', $text);
        $text = preg_replace('/[ \t]+\n/', "\n", $text);
        $text = preg_replace('/\n{3,}/', "\n\n", $text);

        return trim($text);
    }

    private static function body(string $html): Element
    {
        $doc = HTMLDocument::createFromString(
            '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>'.$html.'</body></html>',
            LIBXML_NOERROR,
            'UTF-8',
        );

        return $doc->body;
    }

    private static function children(Node $parent, int $depth): string
    {
        $out = '';
        foreach ($parent->childNodes as $child) {
            $out .= self::node($child, $depth);
        }

        return $out;
    }

    private static function node(Node $node, int $depth): string
    {
        if ($node instanceof Text) {
            return htmlspecialchars($node->data, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        if (! $node instanceof Element) {
            return ''; // comentarios, instrucciones de proceso
        }

        $name = strtolower($node->localName);
        if (in_array($name, self::DROP, true)) {
            return '';
        }
        if ($depth >= self::MAX_DEPTH) {
            return htmlspecialchars($node->textContent ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        // Matriz 2, renglón 60: imagen clave del propio sistema. Solo con el enlace exacto de una imagen
        // del informe (el estudio se comprueba al guardar y al imprimir: Support\Informes\ReportImages);
        // cualquier otro src (externo, data:, javascript:) se descarta.
        if ($name === 'img') {
            return self::image($node);
        }

        $inner = self::children($node, $depth + 1);
        $tag = self::TAGS[$name] ?? null;

        if ($tag === null) {
            // Etiqueta no permitida (span, font, a, img, o:p…): fuera, con su texto. Lo que el estilo
            // en línea decía de negritas, cursivas o subrayado se conserva como etiqueta.
            return self::inlineStyle($node, $inner);
        }
        if (in_array($tag, self::VOID, true)) {
            return "<{$tag}>";
        }

        return "<{$tag}".self::attributes($node, $name, $tag).">{$inner}</{$tag}>";
    }

    private static function image(Element $node): string
    {
        $src = trim((string) $node->getAttribute('src'));
        if (preg_match(\App\Support\Informes\ReportImages::SRC_PATTERN, $src, $m) !== 1) {
            return '';
        }
        $alt = htmlspecialchars(mb_substr(trim((string) $node->getAttribute('alt')), 0, 191), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<img src="/informes/imagenes/'.(int) $m[1].'" alt="'.$alt.'">';
    }

    private static function inlineStyle(Element $node, string $inner): string
    {
        $style = strtolower((string) $node->getAttribute('style'));
        if ($inner === '' || $style === '') {
            return $inner;
        }
        if (preg_match('/text-decoration[^;]*underline/', $style)) {
            $inner = "<u>{$inner}</u>";
        }
        if (preg_match('/font-style\s*:\s*italic/', $style)) {
            $inner = "<em>{$inner}</em>";
        }
        if (preg_match('/font-weight\s*:\s*(bold|bolder|[6-9]00)/', $style)) {
            $inner = "<strong>{$inner}</strong>";
        }

        return $inner;
    }

    private static function attributes(Element $node, string $name, string $tag): string
    {
        $attrs = [];
        if ($tag === 'td' || $tag === 'th') {
            foreach (['colspan', 'rowspan'] as $span) {
                $value = (int) $node->getAttribute($span);
                if ($value > 1 && $value <= 50) {
                    $attrs[] = "{$span}=\"{$value}\"";
                }
            }
        }
        if ($tag === 'ol') {
            $start = (int) $node->getAttribute('start');
            if ($start > 1 && $start <= 1000) {
                $attrs[] = "start=\"{$start}\"";
            }
        }

        $align = $name === 'center' ? 'center' : self::alignment($node);
        if ($align !== null && in_array($tag, self::ALIGNABLE, true)) {
            $attrs[] = "style=\"text-align:{$align}\"";
        }

        return $attrs === [] ? '' : ' '.implode(' ', $attrs);
    }

    private static function alignment(Element $node): ?string
    {
        $style = strtolower((string) $node->getAttribute('style'));
        $value = preg_match('/text-align\s*:\s*([a-z]+)/', $style, $m) ? $m[1] : strtolower((string) $node->getAttribute('align'));

        return in_array($value, ['left', 'right', 'center', 'justify'], true) ? $value : null;
    }

    /** Recorre el HTML ya saneado y lo aplana a texto. */
    private static function plain(Node $parent, bool $pre, string $list = ''): string
    {
        $out = '';
        $index = $list === 'ol' && $parent instanceof Element ? max(1, (int) $parent->getAttribute('start')) - 1 : 0;
        foreach ($parent->childNodes as $child) {
            if ($child instanceof Text) {
                $out .= $pre ? $child->data : preg_replace('/\s+/u', ' ', $child->data);

                continue;
            }
            if (! $child instanceof Element) {
                continue;
            }

            $name = $child->localName;
            $inner = fn (string $nested = '') => self::plain($child, $pre || $name === 'pre', $nested);

            $out .= match ($name) {
                'br' => "\n",
                'hr' => "\n----\n",
                'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre', 'table' => "\n\n".trim($inner())."\n\n",
                'div', 'caption' => "\n".trim($inner())."\n",
                'ul', 'ol' => "\n".$inner($name)."\n",
                'li' => "\n".($list === 'ol' ? (++$index).'. ' : '• ').trim($inner()),
                'tr' => "\n".implode(' | ', array_map('trim', self::cells($child))),
                default => $inner(),
            };
        }

        return $out;
    }

    /** @return list<string> */
    private static function cells(Element $row): array
    {
        $cells = [];
        foreach ($row->childNodes as $cell) {
            if ($cell instanceof Element && in_array($cell->localName, ['td', 'th'], true)) {
                $cells[] = preg_replace('/\s+/u', ' ', self::plain($cell, false));
            }
        }

        return $cells;
    }
}

<?php

namespace App\Support;

use Dom\Comment;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;

/**
 * Sanea el HTML de una interpretación para mostrarlo en el portal del paciente (v-html).
 *
 * Lista blanca estricta: solo etiquetas de formato y tablas, sin ningún atributo salvo
 * colspan/rowspan numéricos. Lo peligroso (script, style, iframe, svg, formularios, imágenes…) se
 * descarta con su contenido; lo desconocido se desenvuelve y conserva su texto. La salida se arma
 * escapando cada texto, así que siempre es HTML bien formado. Usa el parser HTML5 de PHP 8.4+.
 */
class ClinicalHtmlSanitizer
{
    private const ALLOWED = [
        'p', 'br', 'hr', 'div', 'span', 'strong', 'b', 'em', 'i', 'u', 's', 'sub', 'sup', 'small',
        'blockquote', 'pre', 'code', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption',
    ];

    private const VOID = ['br', 'hr'];

    private const DROP_WITH_CONTENT = [
        'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'svg', 'math',
        'template', 'noscript', 'form', 'input', 'textarea', 'select', 'button', 'option', 'link', 'meta',
        'base', 'img', 'picture', 'video', 'audio', 'source', 'track', 'canvas', 'head', 'title',
    ];

    public function clean(?string $html): string
    {
        $html = (string) $html;
        if (trim($html) === '') {
            return '';
        }

        // Texto plano (sin etiquetas): mismo tratamiento que el PDF.
        if (! preg_match('/<[a-z!\/][^>]*>/i', $html)) {
            return nl2br(e($html), false);
        }

        $doc = HTMLDocument::createFromString(
            '<!DOCTYPE html><html><body>'.$html.'</body></html>',
            LIBXML_NOERROR,
        );

        return $this->children($doc->body);
    }

    private function children(Node $node): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= $this->node($child);
        }

        return $out;
    }

    private function node(Node $node): string
    {
        if ($node instanceof Text) {
            return htmlspecialchars($node->data, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        }

        if ($node instanceof Comment || ! $node instanceof Element) {
            return '';
        }

        $tag = strtolower($node->localName);

        if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
            return '';
        }

        if (! in_array($tag, self::ALLOWED, true)) {
            return $this->children($node);
        }

        if (in_array($tag, self::VOID, true)) {
            return "<{$tag}>";
        }

        return "<{$tag}{$this->attributes($tag, $node)}>".$this->children($node)."</{$tag}>";
    }

    private function attributes(string $tag, Element $node): string
    {
        if (! in_array($tag, ['td', 'th'], true)) {
            return '';
        }

        $attrs = '';
        foreach (['colspan', 'rowspan'] as $name) {
            $value = $node->getAttribute($name);
            if ($value !== null && ctype_digit($value) && (int) $value > 0 && (int) $value <= 50) {
                $attrs .= " {$name}=\"".(int) $value.'"';
            }
        }

        return $attrs;
    }
}

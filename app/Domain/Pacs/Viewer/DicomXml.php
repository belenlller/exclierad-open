<?php

declare(strict_types=1);

namespace App\Domain\Pacs\Viewer;

use DOMDocument;
use DOMElement;

/**
 * Arma el XML que entiende `xml2dcm` de DCMTK (el mismo formato que produce `dcm2xml`): un `data-set` con
 * `element` y `sequence`/`item`. El texto va en UTF-8 en el XML; el objeto declara en (0008,0005) el juego con que
 * se construye (ISO_IR 192 por omisión) y xml2dcm convierte a ese juego al escribir. Con ISO_IR 100 cada valor de
 * texto se lleva antes al repertorio de Latin-1 (DicomCharset), para que lo declarado y lo escrito coincidan.
 */
final class DicomXml
{
    private DOMDocument $doc;

    private DOMElement $dataSet;

    public function __construct(public readonly string $charset = DicomCharset::UTF8)
    {
        $this->doc = new DOMDocument('1.0', 'UTF-8');
        $this->doc->formatOutput = true;
        $root = $this->doc->createElement('file-format');
        $this->doc->appendChild($root);
        // xml2dcm exige el encabezado aunque vaya vacío: lo completa al escribir el archivo.
        $meta = $this->doc->createElement('meta-header');
        $meta->setAttribute('xfer', '1.2.840.10008.1.2.1');
        $meta->setAttribute('name', 'Little Endian Explicit');
        $root->appendChild($meta);
        $this->dataSet = $this->doc->createElement('data-set');
        $this->dataSet->setAttribute('xfer', '1.2.840.10008.1.2.1');
        $this->dataSet->setAttribute('name', 'Little Endian Explicit');
        $root->appendChild($this->dataSet);
        // Primero en el data-set: xml2dcm toma de aquí el juego al que convierte el texto que sigue.
        $this->el($this->dataSet, '0008,0005', 'CS', $charset);
    }

    public function root(): DOMElement
    {
        return $this->dataSet;
    }

    /**
     * Agrega un elemento. Un arreglo se vuelve un valor múltiple separado por «\». Null o '' deja el elemento
     * vacío (tipo 2).
     *
     * @param  string|int|float|list<string|int|float>|null  $value
     */
    public function el(DOMElement $parent, string $tag, string $vr, string|int|float|array|null $value): DOMElement
    {
        $node = $this->doc->createElement('element');
        $node->setAttribute('tag', strtolower($tag));
        $node->setAttribute('vr', $vr);
        $text = is_array($value) ? implode('\\', array_map(fn ($v) => self::scalar($v), $value)) : self::scalar($value);
        if ($this->charset === DicomCharset::LATIN1 && in_array($vr, DicomCharset::TEXT_VRS, true)) {
            $text = DicomCharset::toLatin1($text);
        }
        $node->appendChild($this->doc->createTextNode($text));
        $parent->appendChild($node);

        return $node;
    }

    /** Texto libre en el repertorio del juego del objeto, recortado a `$max` caracteres después de transliterar. */
    public function text(string $value, int $max): string
    {
        return mb_substr($this->charset === DicomCharset::LATIN1 ? DicomCharset::toLatin1($value) : $value, 0, $max);
    }

    /**
     * Agrega una secuencia; cada elemento de `$items` es un callable que recibe el nodo `item` y lo llena.
     *
     * @param  list<callable(DOMElement): void>  $items
     */
    public function seq(DOMElement $parent, string $tag, array $items): DOMElement
    {
        $node = $this->doc->createElement('sequence');
        $node->setAttribute('tag', strtolower($tag));
        $node->setAttribute('vr', 'SQ');
        foreach ($items as $fill) {
            $item = $this->doc->createElement('item');
            $fill($item);
            $node->appendChild($item);
        }
        $parent->appendChild($node);

        return $node;
    }

    public function save(string $path): void
    {
        $this->doc->save($path);
    }

    private static function scalar(string|int|float|null $v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_float($v)) {
            // DS y FL: sin notación científica ni ceros de sobra.
            $s = rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');

            return $s === '-0' ? '0' : $s;
        }

        return (string) $v;
    }
}

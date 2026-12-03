<?php

namespace App\Domain\Informes\Documents;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Lector de HL7 CDA R2 (matriz 2, renglones 61 y 62). Saca del encabezado los datos demográficos
 * (recordTarget/patientRole) como XDSDocumentEntry.sourcePatientInfo, el título, la fecha y el autor;
 * del cuerpo, el PDF anexo (nonXMLBody en base64) o las secciones narrativas (structuredBody) como
 * HTML que después se sanea con lista blanca.
 *
 * Seguridad: se rechaza cualquier DOCTYPE (entidades externas o expansión de entidades) y se carga
 * sin red (LIBXML_NONET). Nada del documento se ejecuta ni se pinta crudo.
 */
final class CdaReader
{
    public const NS = 'urn:hl7-org:v3';

    private DOMXPath $xp;

    private function __construct(private readonly DOMDocument $doc)
    {
        $this->xp = new DOMXPath($doc);
        $this->xp->registerNamespace('h', self::NS);
    }

    /** null si no es XML bien formado o no es un ClinicalDocument de HL7 v3. */
    public static function parse(string $xml): ?self
    {
        $doc = self::load($xml);
        if (! $doc || $doc->documentElement?->localName !== 'ClinicalDocument' || $doc->documentElement->namespaceURI !== self::NS) {
            return null;
        }

        return new self($doc);
    }

    /** XML bien formado, sin DOCTYPE y sin red; null si no. */
    public static function load(string $xml): ?DOMDocument
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            return null;
        }
        $doc = new DOMDocument;
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        // Segunda barrera: un DOCTYPE que el filtro de texto no vio (por ejemplo, en UTF-16) también se rechaza.
        return $ok && $doc->doctype === null ? $doc : null;
    }

    private function value(string $query, ?DOMElement $ctx = null): string
    {
        $nodes = $this->xp->query($query, $ctx);

        return $nodes && $nodes->length ? trim(preg_replace('/\s+/u', ' ', $nodes->item(0)->nodeValue)) : '';
    }

    /**
     * Datos demográficos del encabezado como sourcePatientInfo de XDS (ITI TF-3 4.2.3.2.23):
     * PID-3 identificador^^^&raíz&ISO, PID-5 apellido^nombre, PID-7 nacimiento, PID-8 sexo,
     * PID-11 domicilio. Se guardan también legibles.
     */
    public function sourcePatientInfo(): array
    {
        $role = '/h:ClinicalDocument/h:recordTarget/h:patientRole';
        $ext = $this->value("$role/h:id/@extension");
        $root = $this->value("$role/h:id/@root");
        $family = $this->value("$role/h:patient/h:name/h:family");
        $given = implode(' ', array_map(fn ($n) => trim($n->nodeValue), iterator_to_array($this->xp->query("$role/h:patient/h:name/h:given") ?: [])));
        $birth = $this->value("$role/h:patient/h:birthTime/@value");
        $sex = $this->value("$role/h:patient/h:administrativeGenderCode/@code");
        $addr = array_map(fn ($q) => $this->value("$role/h:addr/h:$q"), ['streetAddressLine', 'city', 'state', 'postalCode', 'country']);

        return array_filter([
            'PID-3' => $ext !== '' ? $ext.'^^^&'.$root.'&ISO' : '',
            'PID-5' => trim($family.'^'.$given, '^'),
            'PID-7' => preg_match('/^\d{8}/', $birth) ? substr($birth, 0, 8) : '',
            'PID-8' => in_array(strtoupper($sex), ['M', 'F', 'U', 'O', 'A', 'N'], true) ? strtoupper($sex) : '',
            'PID-11' => trim($addr[0].'^^'.$addr[1].'^'.$addr[2].'^'.$addr[3].'^'.$addr[4], '^'),
        ], fn ($v) => $v !== '');
    }

    public function header(): array
    {
        $time = $this->value('/h:ClinicalDocument/h:effectiveTime/@value');
        $author = $this->value('/h:ClinicalDocument/h:author/h:assignedAuthor/h:assignedPerson/h:name');
        $org = $this->value('/h:ClinicalDocument/h:custodian/h:assignedCustodian/h:representedCustodianOrganization/h:name');

        return array_filter([
            'title' => mb_substr($this->value('/h:ClinicalDocument/h:title'), 0, 191),
            'effective_time' => preg_match('/^\d{8}/', $time) ? substr($time, 0, 8) : null,
            'author' => mb_substr($author, 0, 191),
            'custodian' => mb_substr($org, 0, 191),
            'type' => $this->value('/h:ClinicalDocument/h:code/@displayName') ?: $this->value('/h:ClinicalDocument/h:code/@code'),
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** PDF anexo (nonXMLBody/text en base64 con mediaType application/pdf), o null. */
    public function pdfAttachment(): ?string
    {
        $text = $this->xp->query('/h:ClinicalDocument/h:component/h:nonXMLBody/h:text')->item(0);
        if (! $text instanceof DOMElement || strtolower($text->getAttribute('mediaType')) !== 'application/pdf'
            || strtoupper($text->getAttribute('representation')) !== 'B64') {
            return null;
        }
        $bytes = base64_decode(preg_replace('/\s+/', '', $text->nodeValue), true);

        return $bytes !== false && str_starts_with($bytes, '%PDF') ? $bytes : null;
    }

    /** Secciones narrativas del structuredBody como HTML (a sanear después). */
    public function narrativeHtml(): string
    {
        $out = '';
        foreach ($this->xp->query('/h:ClinicalDocument/h:component/h:structuredBody//h:section') as $section) {
            $title = $this->value('h:title', $section);
            $text = $this->xp->query('h:text', $section)->item(0);
            if ($title !== '') {
                $out .= '<h3>'.htmlspecialchars($title, ENT_QUOTES, 'UTF-8').'</h3>';
            }
            if ($text instanceof DOMElement) {
                $out .= $this->narrative($text);
            }
        }

        return $out;
    }

    /** Bloque narrativo de CDA (paragraph, list, item, table, content, br…) a etiquetas HTML equivalentes. */
    private function narrative(\DOMNode $node): string
    {
        $map = ['paragraph' => 'p', 'list' => 'ul', 'item' => 'li', 'table' => 'table', 'thead' => 'thead', 'tbody' => 'tbody',
            'tr' => 'tr', 'th' => 'th', 'td' => 'td', 'caption' => 'caption', 'br' => 'br'];
        $out = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $out .= htmlspecialchars($child->nodeValue, ENT_QUOTES, 'UTF-8');

                continue;
            }
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = $map[$child->localName] ?? null;
            if ($child->localName === 'list' && strtolower($child->getAttribute('listType')) === 'ordered') {
                $tag = 'ol';
            }
            if ($tag === 'br') {
                $out .= '<br>';
            } elseif ($tag) {
                $out .= "<{$tag}>".$this->narrative($child)."</{$tag}>";
            } else {
                // content, sub, sup, footnote, renderMultiMedia…: se conserva solo el texto.
                $out .= $this->narrative($child);
            }
        }

        return $out;
    }
}

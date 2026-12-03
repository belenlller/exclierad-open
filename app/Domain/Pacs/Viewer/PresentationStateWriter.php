<?php

declare(strict_types=1);

namespace App\Domain\Pacs\Viewer;

use DOMElement;
use Illuminate\Support\Facades\Log;

/**
 * Estado de presentación en escala de grises (Grayscale Softcopy Presentation State, perfil IHE CPI) con las
 * anotaciones del visor: formas, flechas con texto, color, grosor y letra (Line Style y Text Style), la ventana
 * y el área mostrada. Se arma en XML, se convierte con `xml2dcm` y se valida con `dcmpschk` antes de guardarlo.
 *
 * Cada anotación es un grupo gráfico (Graphic Group) cuya etiqueta es la herramienta del visor; así, al
 * releerlo, el visor recrea la misma herramienta y otro visor ve las formas estándar.
 */
final class PresentationStateWriter
{
    public const SOP_CLASS = '1.2.840.10008.5.1.4.1.1.11.1';

    public const LAYER = 'ANOTACIONES';

    public function __construct(private readonly Dcmtk $dcmtk) {}

    /**
     * @param  array<string, string|null>  $study  datos del paciente y del estudio (ViewerStudy::header)
     * @param  array<string, mixed>  $ps  label, description, creator, images, annotations, voi, modality_lut
     * @return array{path: string, sop: string, series: string, validation: string}
     */
    public function write(array $study, array $ps, string $dir): array
    {
        $sop = DicomUid::make();
        $series = DicomUid::make();
        // Juego de caracteres según la identidad que se copia de las imágenes: ISO_IR 100 si cabe en Latin-1 (todo
        // el español), ISO_IR 192 si no. Razón en DicomCharset y en docs/DICOM_CONFORMANCE_STATEMENT.md, sección 5.
        $charset = DicomCharset::forIdentity([
            $study['patient_name'] ?? '', $study['patient_id'] ?? '', $study['referring'] ?? '',
            $study['accession'] ?? '', $study['study_id'] ?? '',
        ]);
        $x = new DicomXml($charset);
        $r = $x->root();
        $now = now();
        $images = array_values($ps['images'] ?? []);
        $sopClassOf = [];
        foreach ($images as $img) {
            $sopClassOf[$img['sop']] = $img['sopClass'];
        }

        $x->el($r, '0008,0012', 'DA', $now->format('Ymd'));
        $x->el($r, '0008,0013', 'TM', $now->format('His'));
        $x->el($r, '0008,0016', 'UI', self::SOP_CLASS);
        $x->el($r, '0008,0018', 'UI', $sop);
        $x->el($r, '0008,0020', 'DA', $study['study_date'] ?? '');
        $x->el($r, '0008,0021', 'DA', $now->format('Ymd'));
        $x->el($r, '0008,0030', 'TM', $study['study_time'] ?? '');
        $x->el($r, '0008,0031', 'TM', $now->format('His'));
        $x->el($r, '0008,0050', 'SH', $study['accession'] ?? '');
        $x->el($r, '0008,0060', 'CS', 'PR');
        $x->el($r, '0008,0070', 'LO', $x->text((string) brand('product'), 64));
        $x->el($r, '0008,0090', 'PN', $study['referring'] ?? '');
        $x->el($r, '0008,103e', 'LO', 'ESTADO DE PRESENTACION');

        // Series referenciadas (Presentation State Relationship).
        $bySeries = [];
        foreach ($images as $img) {
            $bySeries[$img['series']][] = $img;
        }
        $x->seq($r, '0008,1115', array_map(fn ($uid) => function (DOMElement $it) use ($x, $uid, $bySeries) {
            $this->refImages($x, $it, $bySeries[$uid]);
            $x->el($it, '0020,000e', 'UI', $uid);
        }, array_keys($bySeries)));

        $x->el($r, '0010,0010', 'PN', $study['patient_name'] ?? '');
        $x->el($r, '0010,0020', 'LO', $study['patient_id'] ?? '');
        $x->el($r, '0010,0030', 'DA', $study['patient_birth_date'] ?? '');
        $x->el($r, '0010,0040', 'CS', $study['patient_sex'] ?? '');
        $x->el($r, '0020,000d', 'UI', $study['study_uid']);
        $x->el($r, '0020,000e', 'UI', $series);
        $x->el($r, '0020,0010', 'SH', $study['study_id'] ?? '');
        $x->el($r, '0020,0011', 'IS', 9001);
        $x->el($r, '0020,0013', 'IS', 1);

        // LUT de modalidad (TC: UH), igual a la de las imágenes.
        if (! empty($ps['modality_lut'])) {
            $x->el($r, '0028,1052', 'DS', (float) $ps['modality_lut']['intercept']);
            $x->el($r, '0028,1053', 'DS', (float) $ps['modality_lut']['slope']);
            $x->el($r, '0028,1054', 'LO', ($ps['modality_lut']['type'] ?? '') === 'HU' ? 'HU' : 'US');
        }

        // Ventana (Softcopy VOI LUT) para todas las imágenes referenciadas.
        if (! empty($ps['voi']['window'])) {
            $x->seq($r, '0028,3110', [function (DOMElement $it) use ($x, $images, $ps) {
                $this->refImages($x, $it, $images);
                $x->el($it, '0028,1050', 'DS', (float) $ps['voi']['center']);
                $x->el($it, '0028,1051', 'DS', max(1.0, (float) $ps['voi']['window']));
            }]);
        }

        [$annItems, $groups, $layerColor] = $this->annotations($x, $ps['annotations'] ?? [], $sopClassOf);
        if ($annItems !== []) {
            $x->seq($r, '0070,0001', $annItems);
        }

        // Área mostrada: toda la imagen, ajustada a la pantalla. Una entrada por tamaño y espaciado distintos.
        $areas = [];
        foreach ($images as $img) {
            $rows = (int) ($img['rows'] ?? 0);
            $cols = (int) ($img['columns'] ?? 0);
            $sp = $img['pixel_spacing'] ?? null;
            $key = $rows.'x'.$cols.'@'.(is_array($sp) ? implode('/', $sp) : '');
            $areas[$key]['rows'] = max(1, $rows);
            $areas[$key]['cols'] = max(1, $cols);
            $areas[$key]['spacing'] = is_array($sp) && count($sp) === 2 ? array_map('floatval', $sp) : null;
            $areas[$key]['images'][] = $img;
        }
        $x->seq($r, '0070,005a', array_map(fn ($a) => function (DOMElement $it) use ($x, $a) {
            $this->refImages($x, $it, $a['images']);
            $x->el($it, '0070,0052', 'SL', [1, 1]);
            $x->el($it, '0070,0053', 'SL', [$a['cols'], $a['rows']]);
            $x->el($it, '0070,0100', 'CS', 'SCALE TO FIT');
            if ($a['spacing']) {
                $x->el($it, '0070,0101', 'DS', $a['spacing']);
            } else {
                $x->el($it, '0070,0102', 'IS', [1, 1]);
            }
        }, array_values($areas)));

        if ($annItems !== []) {
            $x->seq($r, '0070,0060', [function (DOMElement $it) use ($x, $layerColor) {
                $x->el($it, '0070,0002', 'CS', self::LAYER);
                $x->el($it, '0070,0062', 'IS', 1);
                $x->el($it, '0070,0401', 'US', $layerColor);
                $x->el($it, '0070,0068', 'LO', 'Anotaciones del visor');
            }]);
        }

        $x->el($r, '0070,0080', 'CS', self::contentLabel((string) ($ps['label'] ?? 'ANOTACIONES')));
        $x->el($r, '0070,0081', 'LO', $x->text((string) ($ps['description'] ?? $ps['label'] ?? ''), 64));
        $x->el($r, '0070,0082', 'DA', $now->format('Ymd'));
        $x->el($r, '0070,0083', 'TM', $now->format('His'));
        $x->el($r, '0070,0084', 'PN', $x->text((string) ($ps['creator'] ?? ''), 64));
        if ($groups !== []) {
            $x->seq($r, '0070,0234', $groups);
        }
        $x->el($r, '2050,0020', 'CS', 'IDENTITY');

        $xml = $dir.'/'.$sop.'.xml';
        $dcm = $dir.'/'.$sop.'.dcm';
        $x->save($xml);
        $this->dcmtk->mustRun('xml2dcm', [$xml, $dcm]);
        $check = $this->dcmtk->run('dcmpschk', [$dcm]);
        $out = trim($check->output()."\n".$check->errorOutput());
        if ($check->failed() || ! str_contains($out, 'Test passed')) {
            // La salida de dcmpschk repite los valores (el nombre del paciente): ni al navegador ni a la bitácora.
            Log::warning('dcmpschk rechazó un estado de presentación del visor.', ['charset' => $charset, 'errores' => self::validatorErrors($out)]);
            throw new ViewerObjectException('El estado de presentación no pasó la validación de formato DICOM y no se guardó.', 422);
        }
        @unlink($xml);

        return ['path' => $dcm, 'sop' => $sop, 'series' => $series, 'validation' => 'dcmpschk: Test passed'];
    }

    /** @param  list<array<string, mixed>>  $images */
    private function refImages(DicomXml $x, DOMElement $parent, array $images): void
    {
        $x->seq($parent, '0008,1140', array_map(fn ($img) => function (DOMElement $it) use ($x, $img) {
            $x->el($it, '0008,1150', 'UI', $img['sopClass']);
            $x->el($it, '0008,1155', 'UI', $img['sop']);
            if (! empty($img['frame'])) {
                $x->el($it, '0008,1160', 'IS', (int) $img['frame']);
            }
        }, $images));
    }

    /**
     * Anotaciones a objetos gráficos y de texto, agrupadas por imagen, y un grupo gráfico por anotación.
     *
     * @param  list<array<string, mixed>>  $annotations
     * @param  array<string, string>  $sopClassOf
     * @return array{0: list<callable>, 1: list<callable>, 2: array{0:int,1:int,2:int}}
     */
    private function annotations(DicomXml $x, array $annotations, array $sopClassOf): array
    {
        $perImage = [];
        $groups = [];
        $layerColor = CieLab::fromHex('#ffff00');
        $gid = 0;
        foreach ($annotations as $ann) {
            $sop = (string) ($ann['sop'] ?? '');
            if ($sop === '' || ! isset($sopClassOf[$sop])) {
                continue;
            }
            $style = AnnotationStyle::from($ann['style'] ?? []);
            [$graphics, $texts] = AnnotationGeometry::toDicom($ann, $style);
            if ($graphics === [] && $texts === []) {
                continue;
            }
            $gid++;
            if ($gid === 1) {
                $layerColor = CieLab::fromHex($style->color);
            }
            $tool = (string) ($ann['tool'] ?? 'Annotation');
            $groups[] = function (DOMElement $it) use ($x, $gid, $tool, $style) {
                $x->el($it, '0070,0295', 'UL', $gid);
                $x->el($it, '0070,0207', 'LO', $x->text($tool, 64));
                $x->el($it, '0070,0208', 'ST', $style->describe());
            };
            $key = $sop.'#'.(int) ($ann['frame'] ?? 0);
            $perImage[$key]['ref'] = ['sop' => $sop, 'sopClass' => $sopClassOf[$sop], 'frame' => $ann['frame'] ?? null];
            foreach ($graphics as $g) {
                $perImage[$key]['graphics'][] = ['gid' => $gid, 'style' => $style] + $g;
            }
            foreach ($texts as $t) {
                $perImage[$key]['texts'][] = ['gid' => $gid, 'style' => $style] + $t;
            }
        }

        $items = [];
        foreach ($perImage as $entry) {
            $items[] = function (DOMElement $it) use ($x, $entry) {
                $this->refImages($x, $it, [$entry['ref']]);
                $x->el($it, '0070,0002', 'CS', self::LAYER);
                if (! empty($entry['texts'])) {
                    $x->seq($it, '0070,0008', array_map(fn ($t) => fn (DOMElement $o) => $this->textObject($x, $o, $t), $entry['texts']));
                }
                if (! empty($entry['graphics'])) {
                    $x->seq($it, '0070,0009', array_map(fn ($g) => fn (DOMElement $o) => $this->graphicObject($x, $o, $g), $entry['graphics']));
                }
            };
        }

        return [$items, $groups, $layerColor];
    }

    /** @param  array<string, mixed>  $g */
    private function graphicObject(DicomXml $x, DOMElement $o, array $g): void
    {
        /** @var AnnotationStyle $style */
        $style = $g['style'];
        $flat = [];
        foreach ($g['points'] as $p) {
            $flat[] = (float) $p[0];
            $flat[] = (float) $p[1];
        }
        $x->el($o, '0070,0005', 'CS', 'PIXEL');
        $x->el($o, '0070,0020', 'US', 2);
        $x->el($o, '0070,0021', 'US', count($g['points']));
        $x->el($o, '0070,0022', 'FL', $flat);
        $x->el($o, '0070,0023', 'CS', $g['type']);
        if (! empty($g['closed'])) {
            $x->el($o, '0070,0024', 'CS', 'N');
        }
        $x->seq($o, '0070,0232', [function (DOMElement $it) use ($x, $style) {
            $x->el($it, '0070,0244', 'CS', 'OFF');
            $x->el($it, '0070,0245', 'FL', 0.0);
            $x->el($it, '0070,0246', 'FL', 0.0);
            $x->el($it, '0070,0247', 'US', CieLab::fromHex('#000000'));
            $x->el($it, '0070,0251', 'US', CieLab::fromHex($style->color));
            $x->el($it, '0070,0253', 'FL', (float) $style->lineWidth);
            $x->el($it, '0070,0254', 'CS', 'SOLID');
            $x->el($it, '0070,0258', 'FL', 0.0);
            $x->el($it, '0070,0284', 'FL', $style->textOnly ? 0.0 : 1.0);
        }]);
        $x->el($o, '0070,0295', 'UL', $g['gid']);
    }

    /** @param  array<string, mixed>  $t */
    private function textObject(DicomXml $x, DOMElement $o, array $t): void
    {
        /** @var AnnotationStyle $style */
        $style = $t['style'];
        $x->el($o, '0070,0003', 'CS', 'PIXEL');
        if (isset($t['anchor'])) {
            $x->el($o, '0070,0004', 'CS', 'PIXEL');
        }
        $x->el($o, '0070,0006', 'ST', $x->text((string) $t['text'], 1024));
        $x->el($o, '0070,0010', 'FL', [(float) $t['box'][0][0], (float) $t['box'][0][1]]);
        $x->el($o, '0070,0011', 'FL', [(float) $t['box'][1][0], (float) $t['box'][1][1]]);
        $x->el($o, '0070,0012', 'CS', 'LEFT');
        if (isset($t['anchor'])) {
            $x->el($o, '0070,0014', 'FL', [(float) $t['anchor'][0], (float) $t['anchor'][1]]);
            $x->el($o, '0070,0015', 'CS', $style->textOnly ? 'N' : 'Y');
        }
        $x->seq($o, '0070,0231', [function (DOMElement $it) use ($x, $style) {
            $x->el($it, '0070,0227', 'LO', $style->fontName());
            $x->el($it, '0070,0228', 'CS', 'ISO_32000');
            $x->el($it, '0070,0229', 'LO', $style->cssFontName());
            $x->el($it, '0070,0241', 'US', CieLab::fromHex($style->color));
            $x->el($it, '0070,0242', 'CS', 'LEFT');
            $x->el($it, '0070,0243', 'CS', 'TOP');
            $x->el($it, '0070,0244', 'CS', 'OFF');
            $x->el($it, '0070,0245', 'FL', 0.0);
            $x->el($it, '0070,0246', 'FL', 0.0);
            $x->el($it, '0070,0247', 'US', CieLab::fromHex('#000000'));
            $x->el($it, '0070,0248', 'CS', 'N');
            $x->el($it, '0070,0249', 'CS', 'N');
            $x->el($it, '0070,0250', 'CS', 'N');
            $x->el($it, '0070,0258', 'FL', 0.0);
        }]);
        $x->el($o, '0070,0295', 'UL', $t['gid']);
    }

    /**
     * Qué rechazó dcmpschk, sin valores: solo sus líneas «Error:» y «Affected attribute:» (nombre, etiqueta y VR).
     *
     * @return list<string>
     */
    private static function validatorErrors(string $out): array
    {
        preg_match_all('/^E:\s+((?:Error|Affected attribute): [^\r\n\[]*)$/m', $out, $m);

        return array_values(array_unique(array_map('trim', array_slice($m[1], 0, 20))));
    }

    /** Content Label es CS: mayúsculas, dígitos, espacio y guion bajo, máximo 16. */
    public static function contentLabel(string $label): string
    {
        $ascii = strtoupper((string) \Illuminate\Support\Str::ascii($label));
        $clean = trim((string) preg_replace('/[^A-Z0-9_ ]+/', ' ', $ascii));

        return mb_substr($clean !== '' ? $clean : 'ANOTACIONES', 0, 16);
    }
}

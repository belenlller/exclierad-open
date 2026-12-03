<?php

declare(strict_types=1);

namespace App\Domain\Pacs\Viewer;

/**
 * Traducción entre las herramientas del visor (Cornerstone3D) y los objetos de un GSPS. Coordenadas de imagen
 * en píxeles con origen 1,1 (DICOM). Ida: `toDicom`. Vuelta: `toViewer`, que también entiende GSPS de otros
 * equipos (sin grupo gráfico) por el tipo de objeto.
 *
 * Orden de puntos de Cornerstone: elipse [abajo, arriba, izquierda, derecha]; rectángulo [sup-izq, sup-der,
 * inf-izq, inf-der]; círculo [centro, borde]; flecha [punta, texto].
 */
final class AnnotationGeometry
{
    /**
     * @param  array<string, mixed>  $ann
     * @return array{0: list<array{type:string, points:list<array{0:float,1:float}>, closed?:bool}>, 1: list<array{text:string, box:array, anchor?:array}>}
     */
    public static function toDicom(array $ann, AnnotationStyle $style): array
    {
        $pts = self::points($ann['points'] ?? []);
        $poly = self::points($ann['polyline'] ?? []);
        $text = trim((string) ($ann['text'] ?? ''));
        $graphics = [];
        $texts = [];

        switch ((string) ($ann['tool'] ?? '')) {
            case 'ArrowAnnotate':
                if (count($pts) >= 2) {
                    $texts[] = ['text' => $text !== '' ? $text : ' ', 'anchor' => $pts[0], 'box' => self::box($pts[1], $text, $style)];
                }
                $text = '';
                break;
            case 'EllipticalROI':
                if (count($pts) >= 4) {
                    [$bottom, $top, $left, $right] = $pts;
                    $vertical = self::dist($bottom, $top) >= self::dist($left, $right);
                    $graphics[] = ['type' => 'ELLIPSE', 'points' => $vertical ? [$top, $bottom, $left, $right] : [$left, $right, $top, $bottom], 'closed' => true];
                }
                break;
            case 'RectangleROI':
                if (count($pts) >= 4) {
                    [$tl, $tr, $bl, $br] = $pts;
                    $graphics[] = ['type' => 'POLYLINE', 'points' => [$tl, $tr, $br, $bl, $tl], 'closed' => true];
                }
                break;
            case 'CircleROI':
                if (count($pts) >= 2) {
                    $graphics[] = ['type' => 'CIRCLE', 'points' => [$pts[0], $pts[1]], 'closed' => true];
                }
                break;
            case 'PlanarFreehandROI':
            case 'SplineROI':
            case 'LivewireContour':
                $line = $poly ?: $pts;
                if (count($line) >= 3) {
                    $graphics[] = ['type' => 'POLYLINE', 'points' => [...$line, $line[0]], 'closed' => true];
                }
                break;
            case 'CobbAngle':
            case 'Bidirectional':
                if (count($pts) >= 4) {
                    $graphics[] = ['type' => 'POLYLINE', 'points' => [$pts[0], $pts[1]]];
                    $graphics[] = ['type' => 'POLYLINE', 'points' => [$pts[2], $pts[3]]];
                }
                break;
            case 'Probe':
            case 'DragProbe':
                if ($pts) {
                    $graphics[] = ['type' => 'POINT', 'points' => [$pts[0]]];
                }
                break;
            default:
                // Longitud, ángulo y cualquier trazo abierto.
                if (count($pts) >= 2) {
                    $graphics[] = ['type' => 'POLYLINE', 'points' => $pts];
                }
        }

        // Etiqueta de una forma: texto suelto junto al primer punto, sin línea al ancla.
        if ($text !== '' && $graphics !== []) {
            $at = $graphics[0]['points'][0];
            $texts[] = ['text' => $text, 'box' => self::box([$at[0] + 4, $at[1] + 4], $text, $style)];
        }

        return [$graphics, $texts];
    }

    /**
     * Objetos de un grupo gráfico (o sueltos) a una anotación del visor.
     *
     * @param  list<array{type:string, points:list<array{0:float,1:float}>}>  $graphics
     * @param  list<array{text:string, anchor?:array, box:array, anchorVisible?:bool}>  $texts
     * @return array{tool:string, points:list<array{0:float,1:float}>, polyline?:list<array{0:float,1:float}>, text:string}|null
     */
    public static function toViewer(?string $tool, array $graphics, array $texts): ?array
    {
        $text = trim(implode(' ', array_map(fn ($t) => (string) $t['text'], $texts)));
        $g = $graphics[0] ?? null;

        if (($tool === 'ArrowAnnotate' || $g === null) && $texts !== []) {
            $t = $texts[0];
            $anchor = $t['anchor'] ?? null;
            $corner = $t['box'][0] ?? $anchor;
            if ($anchor === null) {
                // Texto suelto de otro equipo: flecha mínima hacia la esquina del recuadro.
                $anchor = [$corner[0] - 1, $corner[1] - 1];
            }

            return ['tool' => 'ArrowAnnotate', 'points' => [$anchor, $corner], 'text' => $text];
        }
        if ($g === null) {
            return null;
        }
        $p = $g['points'];
        $closed = count($p) > 2 && $p[0] == $p[count($p) - 1];

        if (in_array($tool, ['CobbAngle', 'Bidirectional'], true) && count($graphics) >= 2) {
            return ['tool' => $tool, 'points' => [...array_slice($graphics[0]['points'], 0, 2), ...array_slice($graphics[1]['points'], 0, 2)], 'text' => $text];
        }

        switch ($g['type']) {
            case 'ELLIPSE':
                if (count($p) < 4) {
                    return null;
                }
                // Cornerstone: [abajo, arriba, izquierda, derecha]. El eje que más se acerca a la vertical va primero.
                $a = [$p[0], $p[1]];
                $b = [$p[2], $p[3]];
                $vertA = abs($a[0][1] - $a[1][1]) >= abs($a[0][0] - $a[1][0]);
                [$vert, $hor] = $vertA ? [$a, $b] : [$b, $a];
                usort($vert, fn ($m, $n) => $n[1] <=> $m[1]);
                usort($hor, fn ($m, $n) => $m[0] <=> $n[0]);

                return ['tool' => 'EllipticalROI', 'points' => [$vert[0], $vert[1], $hor[0], $hor[1]], 'text' => $text];
            case 'CIRCLE':
                return count($p) >= 2 ? ['tool' => 'CircleROI', 'points' => [$p[0], $p[1]], 'text' => $text] : null;
            case 'POINT':
                return ['tool' => 'Probe', 'points' => [$p[0]], 'text' => $text];
            case 'POLYLINE':
            case 'INTERPOLATED':
                if ($closed && ($tool === 'RectangleROI' || ($tool === null && count($p) === 5 && self::axisAligned($p)))) {
                    return ['tool' => 'RectangleROI', 'points' => [$p[0], $p[1], $p[3], $p[2]], 'text' => $text];
                }
                if ($closed || in_array($tool, ['PlanarFreehandROI', 'SplineROI', 'LivewireContour'], true)) {
                    $line = $closed ? array_slice($p, 0, -1) : $p;

                    return ['tool' => 'PlanarFreehandROI', 'points' => [$line[0], $line[(int) floor(count($line) / 2)]], 'polyline' => $line, 'text' => $text];
                }
                if (count($p) === 3 || $tool === 'Angle') {
                    return ['tool' => 'Angle', 'points' => array_slice($p, 0, 3), 'text' => $text];
                }

                return ['tool' => 'Length', 'points' => array_slice($p, 0, 2), 'text' => $text];
        }

        return null;
    }

    /** @return list<array{0:float,1:float}> */
    private static function points(mixed $raw): array
    {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $p) {
            if (is_array($p) && count($p) >= 2 && is_numeric($p[0]) && is_numeric($p[1])) {
                $out[] = [round((float) $p[0], 2), round((float) $p[1], 2)];
            }
            if (count($out) >= 2000) {
                break;
            }
        }

        return $out;
    }

    /** Recuadro del texto en píxeles de imagen, aproximado por el número de letras y el tamaño. */
    private static function box(array $at, string $text, AnnotationStyle $style): array
    {
        $w = max(10.0, mb_strlen($text) * $style->fontSize * 0.6);
        $h = $style->fontSize * 1.4;

        return [[$at[0], $at[1]], [$at[0] + $w, $at[1] + $h]];
    }

    private static function dist(array $a, array $b): float
    {
        return hypot($a[0] - $b[0], $a[1] - $b[1]);
    }

    private static function axisAligned(array $p): bool
    {
        for ($i = 0; $i < 4; $i++) {
            if (abs($p[$i][0] - $p[$i + 1][0]) > 0.01 && abs($p[$i][1] - $p[$i + 1][1]) > 0.01) {
                return false;
            }
        }

        return true;
    }
}

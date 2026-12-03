<?php

declare(strict_types=1);

namespace App\Domain\Pacs\Viewer;

/**
 * Lee un GSPS o un KO (propio o de otro equipo) con `dcm2json` de DCMTK y lo devuelve como lo usa el visor:
 * anotaciones por imagen con su herramienta, puntos, texto y estilo, la ventana, y las imágenes clave.
 */
final class ViewerObjectReader
{
    public function __construct(private readonly Dcmtk $dcmtk) {}

    /** @return array<string, mixed>|null null si el archivo no es un GSPS ni un KO */
    public function read(string $path): ?array
    {
        $result = $this->dcmtk->mustRun('dcm2json', [$path]);
        $ds = json_decode($result->output(), true);
        if (! is_array($ds)) {
            throw new ViewerObjectException('dcm2json no devolvió un objeto DICOM legible.', 422);
        }

        $class = self::str($ds, '00080016');
        $base = [
            'sop' => self::str($ds, '00080018'),
            'series' => self::str($ds, '0020000E'),
            'study' => self::str($ds, '0020000D'),
            'date' => self::date(self::str($ds, '00700082') ?? self::str($ds, '00080023') ?? self::str($ds, '00080012')),
            'time' => self::time(self::str($ds, '00700083') ?? self::str($ds, '00080033') ?? self::str($ds, '00080013')),
        ];

        return match ($class) {
            PresentationStateWriter::SOP_CLASS => $base + $this->presentationState($ds),
            KeyObjectWriter::SOP_CLASS => $base + $this->keyObject($ds),
            default => null,
        };
    }

    /** @param  array<string, mixed>  $ds */
    private function presentationState(array $ds): array
    {
        // Grupos gráficos: herramienta del visor y estilo.
        $groups = [];
        foreach (self::items($ds, '00700234') as $g) {
            $groups[(int) self::str($g, '00700295')] = ['tool' => self::str($g, '00700207'), 'style' => self::str($g, '00700208')];
        }

        $layerColor = null;
        foreach (self::items($ds, '00700060') as $layer) {
            $lab = $layer['00700401']['Value'] ?? null;
            if (is_array($lab)) {
                $layerColor = CieLab::toHex($lab);
            }
        }

        // Objetos por grupo (o sueltos) y por imagen.
        $buckets = [];
        foreach (self::items($ds, '00700001') as $ann) {
            $images = self::refImages($ann);
            foreach (self::items($ann, '00700009') as $o) {
                $gid = (int) (self::str($o, '00700295') ?? 0);
                $key = $gid > 0 ? 'g'.$gid : 'o'.count($buckets);
                $data = array_map('floatval', $o['00700022']['Value'] ?? []);
                $pts = [];
                for ($i = 0; $i + 1 < count($data); $i += 2) {
                    $pts[] = [$data[$i], $data[$i + 1]];
                }
                $color = self::labOf(self::items($o, '00700232')[0] ?? [], '00700251');
                $buckets[$key]['images'] = $images;
                $buckets[$key]['gid'] = $gid;
                $buckets[$key]['graphics'][] = ['type' => (string) self::str($o, '00700023'), 'points' => $pts];
                $buckets[$key]['color'] ??= $color;
                $buckets[$key]['lineWidth'] ??= (float) (self::str(self::items($o, '00700232')[0] ?? [], '00700253') ?? 1);
            }
            foreach (self::items($ann, '00700008') as $t) {
                $gid = (int) (self::str($t, '00700295') ?? 0);
                $key = $gid > 0 ? 'g'.$gid : 'o'.count($buckets);
                $box = array_map('floatval', array_merge($t['00700010']['Value'] ?? [], $t['00700011']['Value'] ?? []));
                $anchor = isset($t['00700014']['Value']) ? array_map('floatval', $t['00700014']['Value']) : null;
                $entry = ['text' => (string) self::str($t, '00700006'), 'box' => count($box) === 4 ? [[$box[0], $box[1]], [$box[2], $box[3]]] : [[1.0, 1.0], [2.0, 2.0]]];
                if ($anchor !== null && count($anchor) === 2) {
                    $entry['anchor'] = $anchor;
                }
                $buckets[$key]['images'] = $images;
                $buckets[$key]['gid'] = $gid;
                $buckets[$key]['texts'][] = $entry;
                $buckets[$key]['color'] ??= self::labOf(self::items($t, '00700231')[0] ?? [], '00700241');
            }
        }

        $graphics = [];
        foreach ($buckets as $b) {
            $group = $groups[$b['gid']] ?? null;
            $viewer = AnnotationGeometry::toViewer($group['tool'] ?? null, $b['graphics'] ?? [], $b['texts'] ?? []);
            if ($viewer === null) {
                continue;
            }
            $style = AnnotationStyle::parse($group['style'] ?? null, $b['color'] ?? $layerColor);
            if (($group['style'] ?? null) === null) {
                $style = AnnotationStyle::from(['color' => $b['color'] ?? $layerColor ?? '#ffff00', 'lineWidth' => $b['lineWidth'] ?? 1]);
            }
            $graphics[] = $viewer + ['style' => $style->toViewer(), 'images' => $b['images']];
        }

        $voi = null;
        foreach (self::items($ds, '00283110') as $v) {
            $c = self::str($v, '00281050');
            $w = self::str($v, '00281051');
            if ($c !== null && $w !== null) {
                $voi = ['center' => (float) $c, 'window' => (float) $w];
                break;
            }
        }

        $images = [];
        foreach (self::items($ds, '00081115') as $s) {
            foreach (self::refImages($s) as $img) {
                $images[] = $img + ['series' => self::str($s, '0020000E')];
            }
        }

        return [
            'type' => 'PR',
            'label' => self::str($ds, '00700080'),
            'description' => self::str($ds, '00700081'),
            'creator' => self::pn($ds, '00700084'),
            'images' => $images,
            'graphics' => $graphics,
            'voi' => $voi,
        ];
    }

    /** @param  array<string, mixed>  $ds */
    private function keyObject(array $ds): array
    {
        $title = self::items($ds, '0040A043')[0] ?? [];
        $description = null;
        $images = [];
        foreach (self::items($ds, '0040A730') as $item) {
            $type = self::str($item, '0040A040');
            if ($type === 'TEXT') {
                $description = self::str($item, '0040A160');
            } elseif ($type === 'IMAGE') {
                foreach (self::items($item, '00081199') as $ref) {
                    $images[] = [
                        'sopClass' => self::str($ref, '00081150'),
                        'sop' => self::str($ref, '00081155'),
                        'frame' => ($f = self::str($ref, '00081160')) !== null ? (int) $f : null,
                    ];
                }
            }
        }
        // Serie de cada imagen, desde la evidencia.
        $seriesOf = [];
        foreach (self::items($ds, '0040A375') as $ev) {
            foreach (self::items($ev, '00081115') as $s) {
                foreach (self::items($s, '00081199') as $ref) {
                    $seriesOf[(string) self::str($ref, '00081155')] = self::str($s, '0020000E');
                }
            }
        }

        return [
            'type' => 'KO',
            'title' => self::str($title, '00080104'),
            'title_code' => self::str($title, '00080100'),
            'description' => $description,
            'images' => array_map(fn ($i) => $i + ['series' => $seriesOf[$i['sop']] ?? null], $images),
        ];
    }

    /** @return list<array{sop: ?string, sopClass: ?string, frame: ?int}> */
    private static function refImages(array $parent): array
    {
        return array_map(fn ($r) => [
            'sop' => self::str($r, '00081155'),
            'sopClass' => self::str($r, '00081150'),
            'frame' => ($f = self::str($r, '00081160')) !== null ? (int) $f : null,
        ], self::items($parent, '00081140'));
    }

    /** @return list<array<string, mixed>> */
    private static function items(array $ds, string $tag): array
    {
        $v = $ds[strtoupper($tag)]['Value'] ?? $ds[strtolower($tag)]['Value'] ?? [];

        return is_array($v) ? array_values(array_filter($v, 'is_array')) : [];
    }

    private static function str(array $ds, string $tag): ?string
    {
        $v = $ds[strtoupper($tag)]['Value'][0] ?? $ds[strtolower($tag)]['Value'][0] ?? null;
        if (is_array($v)) {
            return isset($v['Alphabetic']) ? (string) $v['Alphabetic'] : null;
        }

        return $v === null ? null : (string) $v;
    }

    private static function pn(array $ds, string $tag): ?string
    {
        $v = self::str($ds, $tag);

        return $v === null ? null : trim(str_replace('^', ' ', $v));
    }

    private static function labOf(array $style, string $tag): ?string
    {
        $lab = $style[$tag]['Value'] ?? null;

        return is_array($lab) && count($lab) === 3 ? CieLab::toHex($lab) : null;
    }

    private static function date(?string $d): ?string
    {
        return $d && preg_match('/^(\d{4})(\d{2})(\d{2})$/', $d, $m) ? "{$m[1]}-{$m[2]}-{$m[3]}" : $d;
    }

    private static function time(?string $t): ?string
    {
        return $t && preg_match('/^(\d{2})(\d{2})/', $t, $m) ? "{$m[1]}:{$m[2]}" : $t;
    }
}

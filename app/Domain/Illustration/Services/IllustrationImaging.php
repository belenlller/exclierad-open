<?php

namespace App\Domain\Illustration\Services;

use App\Domain\Illustration\Exceptions\IllustrationException;

/**
 * Operaciones de imagen de la ilustración (GD puro, sin red): recorte de la zona marcada, medida de
 * la deriva del modelo y recomposición enmascarada.
 *
 * Por qué se manda SOLO el recorte: en la prueba del 2026-11-20, mandando la mastografía completa,
 * el modelo redibujó la mama entera con otra forma en 2 de 3 generaciones. Con el recorte el modelo
 * no tiene la silueta completa que «mejorar», y lo que regresa se pega en su sitio.
 *
 * Por qué se mide la deriva: aun con el recorte, si el modelo cambia el tejido de alrededor, el
 * parche no casa con la imagen. Se compara el recorte original con el generado en el ANILLO
 * EXTERIOR (fuera del círculo marcado), donde no se le pidió cambiar nada. Calibración con las
 * imágenes de esa prueba (recortes de 280 a 467 px, rejilla de 64×64 en gris): la generación que
 * conservó la anatomía dio 0.007; las dos que la redibujaron, 0.116 a 0.141; un desplazamiento de
 * 3 px del original, 0.015. De ahí el umbral por omisión de 0.06 (configurable).
 *
 * Geometría: la zona es un círculo con centro relativo (cx, cy) y radio relativo al LADO MENOR de la
 * imagen. La pantalla dibuja exactamente lo mismo.
 */
class IllustrationImaging
{
    /** Rejilla de comparación para la deriva: suaviza ruido y desalineaciones de un par de píxeles. */
    private const DRIFT_GRID = 64;

    /**
     * Mapa de tejido: la vista se reduce a este lado mayor. La pantalla hace la misma cuenta, a la
     * misma escala, en `MammographyIllustrationTab.vue` (tissueMap): si se cambia aquí, se cambia allá.
     */
    public const TISSUE_SIDE = 160;

    /** Un píxel es tejido si pasa al fondo por más de esto (0 a 255). */
    public const TISSUE_DELTA = 12;

    /** Parte mínima de la imagen en la banda del fondo (±4) para decir que HAY fondo plano. */
    public const BACKGROUND_SHARE = 0.15;

    /** Decodifica y reescala la vista de origen a un tamaño de trabajo manejable. */
    public function loadWorking(string $binary, int $maxSide): \GdImage
    {
        $src = @imagecreatefromstring($binary);
        if ($src === false) {
            throw new IllustrationException('La imagen de origen no es una imagen válida.');
        }

        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1.0, $maxSide / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));

        $out = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($out, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

        return $out;
    }

    /** La zona tiene que caber en la imagen y tener un tamaño razonable. */
    public static function clampRegion(array $region): array
    {
        return [
            'cx' => round(max(0.0, min(1.0, (float) ($region['cx'] ?? 0.5))), 4),
            'cy' => round(max(0.0, min(1.0, (float) ($region['cy'] ?? 0.5))), 4),
            'radius' => round(max(0.02, min(0.25, (float) ($region['radius'] ?? 0.08))), 4),
        ];
    }

    /**
     * Geometría del recorte en píxeles de la imagen de trabajo: un cuadrado de lado
     * 2 × margen × radio (mínimo `minSide`), corrido para que no se salga de la imagen.
     *
     * @return array{w: int, h: int, x: int, y: int, side: int, ccx: float, ccy: float, r: float}
     */
    public function geometry(int $w, int $h, array $region, float $margin, int $minSide): array
    {
        $region = self::clampRegion($region);
        $short = min($w, $h);
        $r = max(2.0, $region['radius'] * $short);
        $side = (int) min($short, max($minSide, (int) round(2 * $margin * $r)));

        $cx = $region['cx'] * $w;
        $cy = $region['cy'] * $h;
        $x = (int) max(0, min($w - $side, (int) round($cx - $side / 2)));
        $y = (int) max(0, min($h - $side, (int) round($cy - $side / 2)));

        return [
            'w' => $w, 'h' => $h, 'x' => $x, 'y' => $y, 'side' => $side,
            // Centro y radio del círculo DENTRO del recorte (puede no estar centrado junto a un borde).
            'ccx' => round($cx - $x, 2), 'ccy' => round($cy - $y, 2), 'r' => round($r, 2),
        ];
    }

    public function crop(\GdImage $work, array $g): \GdImage
    {
        $c = imagecreatetruecolor($g['side'], $g['side']);
        imagecopy($c, $work, 0, 0, $g['x'], $g['y'], $g['side'], $g['side']);

        return $c;
    }

    /** El recorte, escalado al tamaño que maneja bien el modelo, como PNG (sin pérdida). */
    public function toModelInput(\GdImage $crop, int $modelSide): string
    {
        $s = imagecreatetruecolor($modelSide, $modelSide);
        imagecopyresampled($s, $crop, 0, 0, 0, 0, $modelSide, $modelSide, imagesx($crop), imagesy($crop));

        return $this->png($s);
    }

    /**
     * La salida del modelo, llevada al tamaño del recorte y a escala de grises (una mastografía no
     * tiene color; si el modelo tiñe, no se le enseña así a nadie).
     */
    public function fitGenerated(string $binary, int $side): \GdImage
    {
        $gen = @imagecreatefromstring($binary);
        if ($gen === false) {
            throw new IllustrationException('El modelo devolvió una imagen ilegible.');
        }

        $out = imagecreatetruecolor($side, $side);
        imagecopyresampled($out, $gen, 0, 0, 0, 0, $side, $side, imagesx($gen), imagesy($gen));
        imagefilter($out, IMG_FILTER_GRAYSCALE);

        return $out;
    }

    /**
     * Deriva: diferencia absoluta media (0 a 1 sobre la escala de grises) entre el recorte original y
     * el generado, medida solo FUERA del círculo marcado (con 5 % de holgura).
     */
    public function drift(\GdImage $original, \GdImage $generated, array $g): float
    {
        $n = self::DRIFT_GRID;
        $a = $this->grayGrid($original, $n);
        $b = $this->grayGrid($generated, $n);

        $cxr = $g['ccx'] / $g['side'];
        $cyr = $g['ccy'] / $g['side'];
        $rr = ($g['r'] / $g['side']) * 1.05;

        $sum = 0.0;
        $count = 0;
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                $dx = ($x + 0.5) / $n - $cxr;
                $dy = ($y + 0.5) / $n - $cyr;
                if (($dx * $dx + $dy * $dy) <= $rr * $rr) {
                    continue;
                }
                $sum += abs($a[$y * $n + $x] - $b[$y * $n + $x]);
                $count++;
            }
        }

        // Sin anillo que medir (zona que llena el recorte): no hay con qué comprobar → deriva máxima.
        return $count === 0 ? 1.0 : round($sum / ($count * 255), 4);
    }

    /**
     * Recomposición enmascarada (tomada de otro sistema de la familia): del generado solo entra el círculo marcado, pleno hasta
     * el 75 % del radio y desvanecido con coseno hasta el borde. Fuera del círculo los píxeles son los
     * ORIGINALES por construcción.
     */
    public function recompose(\GdImage $work, \GdImage $genCrop, array $g): \GdImage
    {
        $w = imagesx($work);
        $h = imagesy($work);
        $dst = imagecreatetruecolor($w, $h);
        imagecopy($dst, $work, 0, 0, 0, 0, $w, $h);

        $cx = $g['x'] + $g['ccx'];
        $cy = $g['y'] + $g['ccy'];
        $r = max(1.0, (float) $g['r']);

        $x0 = max(0, (int) floor($cx - $r));
        $x1 = min($w - 1, (int) ceil($cx + $r));
        $y0 = max(0, (int) floor($cy - $r));
        $y1 = min($h - 1, (int) ceil($cy + $r));

        for ($y = $y0; $y <= $y1; $y++) {
            $dy = ($y - $cy) / $r;
            for ($x = $x0; $x <= $x1; $x++) {
                $dx = ($x - $cx) / $r;
                $rho = sqrt($dx * $dx + $dy * $dy);
                if ($rho >= 1.0) {
                    continue;
                }
                $gx = $x - $g['x'];
                $gy = $y - $g['y'];
                if ($gx < 0 || $gy < 0 || $gx >= $g['side'] || $gy >= $g['side']) {
                    continue;
                }

                $peso = $rho <= 0.75 ? 1.0 : 0.5 * (1 + cos(M_PI * ($rho - 0.75) / 0.25));
                $co = imagecolorat($dst, $x, $y);
                $cg = imagecolorat($genCrop, $gx, $gy);

                $rr = (int) round((($co >> 16) & 0xFF) * (1 - $peso) + (($cg >> 16) & 0xFF) * $peso);
                $gg = (int) round((($co >> 8) & 0xFF) * (1 - $peso) + (($cg >> 8) & 0xFF) * $peso);
                $bb = (int) round(($co & 0xFF) * (1 - $peso) + ($cg & 0xFF) * $peso);

                imagesetpixel($dst, $x, $y, ($rr << 16) | ($gg << 8) | $bb);
            }
        }

        return $dst;
    }

    /**
     * Qué parte de la vista es tejido y qué parte es fondo, en una miniatura de lado mayor TISSUE_SIDE.
     *
     * El fondo de una mastografía es plano, pero NO siempre negro: la vista que entrega el PACS de la
     * demo (CMMD, VOI LUT sigmoide) lo pinta en 30, no en 0, así que un umbral fijo no sirve. El fondo
     * es la moda del cuarto más oscuro del histograma; solo cuenta como fondo si concentra al menos
     * BACKGROUND_SHARE de la imagen en ±4 niveles. Sin fondo plano (una vista que es toda tejido, una
     * imagen invertida) no se juzga nada: `has_background` = false y toda la imagen cuenta como tejido.
     *
     * @return array{w: int, h: int, lum: list<int>, background: int, threshold: int, has_background: bool}
     */
    public function tissueMap(\GdImage $img): array
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $s = min(1.0, self::TISSUE_SIDE / max($w, $h));
        $tw = max(1, (int) round($w * $s));
        $th = max(1, (int) round($h * $s));
        $t = imagecreatetruecolor($tw, $th);
        imagecopyresampled($t, $img, 0, 0, 0, 0, $tw, $th, $w, $h);

        $lum = [];
        $hist = array_fill(0, 256, 0);
        for ($y = 0; $y < $th; $y++) {
            for ($x = 0; $x < $tw; $x++) {
                $c = imagecolorat($t, $x, $y);
                $l = (int) round(0.299 * (($c >> 16) & 0xFF) + 0.587 * (($c >> 8) & 0xFF) + 0.114 * ($c & 0xFF));
                $lum[] = $l;
                $hist[$l]++;
            }
        }

        $n = $tw * $th;
        $p25 = 255;
        for ($i = 0, $acc = 0; $i < 256; $i++) {
            $acc += $hist[$i];
            if ($acc >= 0.25 * $n) {
                $p25 = $i;
                break;
            }
        }
        $bg = 0;
        for ($i = 0; $i <= $p25; $i++) {
            if ($hist[$i] > $hist[$bg]) {
                $bg = $i;
            }
        }
        $flat = 0;
        for ($i = max(0, $bg - 4); $i <= min(255, $bg + 4); $i++) {
            $flat += $hist[$i];
        }

        return [
            'w' => $tw, 'h' => $th, 'lum' => $lum, 'background' => $bg,
            'threshold' => $bg + self::TISSUE_DELTA,
            'has_background' => $flat / $n >= self::BACKGROUND_SHARE,
        ];
    }

    /**
     * Parte del círculo marcado que es tejido (0 a 1), con la misma geometría que el recorte (radio
     * relativo al lado menor). Null si la vista no tiene fondo plano: entonces no se puede juzgar.
     */
    public function tissueFraction(array $map, array $region): ?float
    {
        if (! $map['has_background']) {
            return null;
        }
        $region = self::clampRegion($region);
        $r = max(1.0, $region['radius'] * min($map['w'], $map['h']));
        $px = $region['cx'] * $map['w'];
        $py = $region['cy'] * $map['h'];

        $in = 0;
        $tissue = 0;
        for ($y = max(0, (int) floor($py - $r)); $y <= min($map['h'] - 1, (int) ceil($py + $r)); $y++) {
            for ($x = max(0, (int) floor($px - $r)); $x <= min($map['w'] - 1, (int) ceil($px + $r)); $x++) {
                if (hypot($x + 0.5 - $px, $y + 0.5 - $py) > $r) {
                    continue;
                }
                $in++;
                $tissue += $map['lum'][$y * $map['w'] + $x] > $map['threshold'] ? 1 : 0;
            }
        }

        return $in === 0 ? null : round($tissue / $in, 4);
    }

    public function png(\GdImage $img): string
    {
        ob_start();
        imagepng($img, null, 6);

        return (string) ob_get_clean();
    }

    public function jpeg(\GdImage $img, int $quality = 90): string
    {
        ob_start();
        imagejpeg($img, null, $quality);

        return (string) ob_get_clean();
    }

    /** @return list<float> luminancia 0..255 en una rejilla n×n */
    private function grayGrid(\GdImage $img, int $n): array
    {
        $s = imagecreatetruecolor($n, $n);
        imagecopyresampled($s, $img, 0, 0, 0, 0, $n, $n, imagesx($img), imagesy($img));
        $out = [];
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                $c = imagecolorat($s, $x, $y);
                $out[] = 0.299 * (($c >> 16) & 0xFF) + 0.587 * (($c >> 8) & 0xFF) + 0.114 * ($c & 0xFF);
            }
        }

        return $out;
    }
}

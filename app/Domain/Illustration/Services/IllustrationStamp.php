<?php

namespace App\Domain\Illustration\Services;

/**
 * Rótulo QUEMADO en los píxeles de toda ilustración que se sirve. Es la salvaguarda real: impedir la
 * descarga en la pantalla es fricción, no seguridad (la captura de pantalla siempre es posible); lo
 * que no se puede capturar sin llevárselo es el aviso escrito dentro de la imagen.
 *
 * Se quema UNA vez, al generar (IllustrationService guarda `_stamped.jpg`); la ruta de la imagen sirve
 * ese archivo tal cual. Cambiar las medidas de aquí solo afecta a las ilustraciones nuevas.
 *
 * Tres marcas, ninguna encima del tejido que se quiere enseñar:
 *  1. Franja AÑADIDA al pie (la imagen crece hacia abajo; no tapa la mama) con el aviso y los datos
 *     del caso: médico, folio, fecha, tipo de hallazgo y etapa.
 *  2. Etiqueta «ILUSTRACIÓN GENERADA» en una esquina superior, sobre el fondo (busca la esquina y el
 *     tamaño que no pisan tejido).
 *  3. Contorno punteado del círculo ilustrado: la paciente ve qué parte es dibujo.
 *
 * Fuente DejaVu en `resources/fonts/` (no depende de `vendor/`). Sin FreeType cae a las fuentes de GD
 * con el texto transliterado: feo, pero el aviso sigue quemado.
 */
class IllustrationStamp
{
    public const WARNING = 'ILUSTRACIÓN GENERADA — NO ES UNA PREDICCIÓN DE SU CASO NI UN DIAGNÓSTICO';

    public const CORNER = 'ILUSTRACIÓN GENERADA';

    /** Colores de la franja: fondo slate-900, aviso blanco, datos slate-200, filete teal. */
    private const BAND_BG = [15, 23, 42];

    /**
     * Ancho al que se mide la legibilidad: la pestaña enseña la ilustración a unos 386 px de ancho
     * (columna derecha, alto máximo 600 px) y el video se graba a 1080p.
     */
    public const PREVIEW_WIDTH = 386;

    /** Alto mínimo de las mayúsculas del aviso, en píxeles de pantalla, con la imagen a PREVIEW_WIDTH. */
    public const MIN_CAP_PX = 11.0;

    /**
     * Tamaño del aviso: ancho de la imagen / 30 (puntos de GD, que dibuja a 96 ppp; las mayúsculas de
     * DejaVu Sans Bold miden 0.965 × el tamaño en píxeles). Con la imagen a 386 px de ancho las
     * mayúsculas quedan de ~12.4 px, sea cual sea la resolución de la vista.
     * Historia: /52 daba ~7.3 px a 386 de ancho (ilegible en el video); antes, con tope de 40 y un solo
     * renglón, ~9 px a 640. Ahora el aviso se parte en dos o tres renglones antes de encoger.
     */
    public const WARN_WIDTH_RATIO = 30;

    /** Tamaño de los datos del caso: ancho / 46 (secundarios; si no caben, se parten en renglones). */
    public const DETAIL_WIDTH_RATIO = 46;

    /**
     * Etiqueta de la esquina: ancho / 36. Crece en la misma proporción que el aviso (en 1709 px de
     * ancho el aviso pasó de 33 a 57 puntos y la etiqueta de 28 a 47). Si a ese tamaño pisaría
     * tejido, se prueba en dos renglones, en la otra esquina y más chica, pero nunca por debajo del
     * tamaño anterior (ancho / 48, tope 28).
     */
    public const CORNER_WIDTH_RATIO = 36;

    /** El aviso nunca se encoge por debajo de esta parte de su tamaño objetivo: antes se parte. */
    private const MIN_SHRINK = 0.9;

    /** Interlineado de los renglones del aviso (solo mayúsculas: no hay descendentes que cuidar). */
    private const WARN_LEADING = 1.35;

    /** Parte máxima de píxeles de tejido que puede haber bajo la etiqueta de la esquina. */
    private const CORNER_MAX_TISSUE = 0.01;

    /**
     * @param  list<string>  $details  líneas de datos del caso (médico/folio/fecha, hallazgo/etapa)
     * @param  array{x: float, y: float, r: float}|null  $circle  círculo ilustrado en píxeles
     * @return array{binary: string, width: int, height: int, band_top: int, text: string, warn_size: int, warn_lines: list<string>, detail_lines: list<array{0: int, 1: string}>, corner: array{x: int, y: int, w: int, h: int, size: int, lines: list<string>, tissue: float}}
     */
    public function stamp(\GdImage $img, array $details, ?array $circle = null): array
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $bold = $this->font('DejaVuSans-Bold.ttf');
        $regular = $this->font('DejaVuSans.ttf') ?? $bold;

        // ── Medidas de la franja ────────────────────────────────────────────────
        $pad = max(8, (int) round($w / 60));
        $maxText = $w - 2 * $pad;
        [$warnSize, $warnLines] = $this->fitWrapped(self::WARNING, self::warnSizeFor($w), $maxText, $bold);
        $detailSize = self::detailSizeFor($w);
        $detailLines = [];
        foreach ($details as $line) {
            array_push($detailLines, ...$this->fitDetail($line, $detailSize, $maxText, $regular));
        }

        $warnLineH = (int) round($warnSize * self::WARN_LEADING);
        $bandH = $pad + count($warnLines) * $warnLineH + (int) round($pad / 2);
        foreach ($detailLines as [$size]) {
            $bandH += (int) round($size * 1.5);
        }
        $bandH += $pad;

        $canvas = imagecreatetruecolor($w, $h + $bandH);
        imagecopy($canvas, $img, 0, 0, 0, 0, $w, $h);

        // ── 3. Contorno punteado de la zona ilustrada ───────────────────────────
        if ($circle) {
            $this->dashedCircle($canvas, $circle['x'], $circle['y'], $circle['r'] + 2, max(2, (int) round($w / 500)));
        }

        // ── 2. Etiqueta en la esquina (se decide con la imagen sin marcas) ──────
        $corner = $this->cornerTag($canvas, $img, $w, $h, $bold);

        // ── 1. Franja al pie ────────────────────────────────────────────────────
        $bg = imagecolorallocate($canvas, ...self::BAND_BG);
        imagefilledrectangle($canvas, 0, $h, $w - 1, $h + $bandH - 1, $bg);
        $teal = imagecolorallocate($canvas, 20, 184, 166);
        imagefilledrectangle($canvas, 0, $h, $w - 1, $h + max(2, (int) round($w / 400)) - 1, $teal);

        $white = imagecolorallocate($canvas, 255, 255, 255);
        $soft = imagecolorallocate($canvas, 226, 232, 240);
        $y = $h + $pad;
        foreach ($warnLines as $line) {
            $y += $warnLineH;
            $this->text($canvas, $warnSize, $pad, $y - (int) round($warnSize * 0.3), $white, $bold, $line, 5);
        }
        $y += (int) round($pad / 2);
        foreach ($detailLines as [$size, $line]) {
            $y += (int) round($size * 1.5);
            $this->text($canvas, $size, $pad, $y - (int) round($size * 0.4), $soft, $regular, $line, 3);
        }

        ob_start();
        imagejpeg($canvas, null, 90);
        $binary = (string) ob_get_clean();

        return [
            'binary' => $binary,
            'width' => $w,
            'height' => $h + $bandH,
            'band_top' => $h,
            'text' => implode("\n", [self::WARNING, ...$details]),
            'warn_size' => $warnSize,
            'warn_lines' => $warnLines,
            'detail_lines' => $detailLines,
            'corner' => $corner,
        ];
    }

    /** Tamaño objetivo del aviso para una imagen de este ancho (en puntos de GD). */
    public static function warnSizeFor(int $width): int
    {
        return max(14, (int) round($width / self::WARN_WIDTH_RATIO));
    }

    /** Tamaño objetivo de los datos del caso para una imagen de este ancho. */
    public static function detailSizeFor(int $width): int
    {
        return max(11, (int) round($width / self::DETAIL_WIDTH_RATIO));
    }

    /** Tamaño objetivo de la etiqueta de la esquina y el tamaño mínimo al que puede bajar. */
    public static function cornerSizesFor(int $width): array
    {
        $floor = max(10, min(28, (int) round($width / 48)));

        return [max($floor, (int) round($width / self::CORNER_WIDTH_RATIO)), $floor];
    }

    /**
     * Etiqueta en una esquina superior, SOBRE EL FONDO: en una mastografía la mama ocupa un lado y el
     * otro es fondo negro. Prueba, del tamaño mayor al menor, uno y dos renglones en las dos esquinas
     * y se queda con la primera caja que no pisa tejido. Si ninguna cabe (imagen sin fondo), queda al
     * tamaño mínimo en la esquina con menos tejido, como antes.
     *
     * @return array{x: int, y: int, w: int, h: int, size: int, lines: list<string>, tissue: float}
     */
    private function cornerTag(\GdImage $canvas, \GdImage $source, int $w, int $h, ?string $bold): array
    {
        [$target, $floor] = self::cornerSizesFor($w);
        $margin = max(8, (int) round($w / 200));
        $threshold = $this->backgroundLevel($source) + IllustrationImaging::TISSUE_DELTA;
        $layouts = [[self::CORNER], explode(' ', self::CORNER, 2)];

        // Del objetivo al mínimo en unos ocho pasos; el mínimo siempre se prueba.
        $step = max(1, (int) round(($target - $floor) / 8));
        $sizes = $target > $floor ? range($target, $floor + 1, $step) : [];
        $sizes[] = $floor;

        // Sin fondo en ninguna esquina: la etiqueta de un renglón al tamaño mínimo, donde haya menos tejido.
        $choice = $this->placeCorner([self::CORNER], $floor, $bold, $source, $w, $margin, $threshold);
        foreach ($sizes as $s) {
            foreach ($layouts as $lines) {
                $box = $this->placeCorner($lines, $s, $bold, $source, $w, $margin, $threshold);
                if ($box['w'] <= $w - 2 * $margin && $box['h'] <= $h / 3 && $box['tissue'] <= self::CORNER_MAX_TISSUE) {
                    $choice = $box;
                    break 2;
                }
            }
        }

        $box = imagecolorallocatealpha($canvas, 0, 0, 0, 25);
        imagefilledrectangle($canvas, $choice['x'], $choice['y'], $choice['x'] + $choice['w'] - 1, $choice['y'] + $choice['h'] - 1, $box);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        $lineH = (int) round($choice['size'] * self::WARN_LEADING);
        $y = $choice['y'] + $choice['pad'];
        foreach ($choice['lines'] as $line) {
            $y += $lineH;
            $this->text($canvas, $choice['size'], $choice['x'] + $choice['pad'], $y - (int) round($choice['size'] * 0.3), $white, $bold, $line, 4);
        }
        unset($choice['pad']);

        return $choice;
    }

    /**
     * La caja de la etiqueta en la esquina superior con menos tejido (a igualdad, la derecha).
     *
     * @return array{x: int, y: int, w: int, h: int, size: int, lines: list<string>, tissue: float, pad: int}
     */
    private function placeCorner(array $lines, int $size, ?string $bold, \GdImage $source, int $w, int $margin, int $threshold): array
    {
        [$boxW, $boxH, $pad] = $this->cornerBox($lines, $size, $bold);
        $best = null;
        foreach ([max($margin, $w - $margin - $boxW), $margin] as $x0) {
            $tissue = $this->tissueShare($source, $x0, $margin, $boxW, $boxH, $threshold);
            if ($best === null || $tissue < $best['tissue']) {
                $best = ['x' => $x0, 'y' => $margin, 'w' => $boxW, 'h' => $boxH, 'size' => $size, 'lines' => $lines, 'tissue' => round($tissue, 4), 'pad' => $pad];
            }
        }

        return $best;
    }

    /** @return array{0: int, 1: int, 2: int} ancho y alto de la caja, y su margen interior */
    private function cornerBox(array $lines, int $size, ?string $bold): array
    {
        $pad = (int) round($size * 0.5);
        $textW = max(array_map(fn ($l) => $bold ? $this->width($l, $size, $bold) : strlen($l) * imagefontwidth(4), $lines));

        return [$textW + 2 * $pad, count($lines) * (int) round($size * self::WARN_LEADING) + 2 * $pad, $pad];
    }

    /**
     * Nivel del fondo: percentil 5 de la luminancia en una rejilla. Misma idea que el mapa de tejido de
     * IllustrationImaging (un píxel es tejido si pasa al fondo por más de TISSUE_DELTA).
     */
    private function backgroundLevel(\GdImage $img): int
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $step = max(1, (int) round(max($w, $h) / 160));
        $hist = array_fill(0, 256, 0);
        $n = 0;
        for ($y = 0; $y < $h; $y += $step) {
            for ($x = 0; $x < $w; $x += $step) {
                $hist[$this->lum($img, $x, $y)]++;
                $n++;
            }
        }
        for ($i = 0, $acc = 0; $i < 256; $i++) {
            $acc += $hist[$i];
            if ($acc >= 0.05 * $n) {
                return $i;
            }
        }

        return 0;
    }

    /** Parte de los píxeles de la caja (más un margen de 4 px) que son tejido. */
    private function tissueShare(\GdImage $img, int $x, int $y, int $w, int $h, int $threshold): float
    {
        $tissue = 0;
        $n = 0;
        $maxX = min(imagesx($img) - 1, $x + $w + 4);
        $maxY = min(imagesy($img) - 1, $y + $h + 4);
        for ($yy = max(0, $y - 4); $yy <= $maxY; $yy += 2) {
            for ($xx = max(0, $x - 4); $xx <= $maxX; $xx += 2) {
                $tissue += $this->lum($img, $xx, $yy) > $threshold ? 1 : 0;
                $n++;
            }
        }

        return $n ? $tissue / $n : 1.0;
    }

    private function lum(\GdImage $img, int $x, int $y): int
    {
        $c = imagecolorat($img, $x, $y);

        return (int) round(0.299 * (($c >> 16) & 0xFF) + 0.587 * (($c >> 8) & 0xFF) + 0.114 * ($c & 0xFF));
    }

    private function dashedCircle(\GdImage $img, float $cx, float $cy, float $r, int $thick): void
    {
        $color = imagecolorallocate($img, 20, 184, 166);
        imagesetthickness($img, $thick);
        $segments = max(24, (int) round(2 * M_PI * $r / 10));
        $step = 360 / $segments;
        for ($i = 0; $i < $segments; $i += 2) {
            imagearc($img, (int) round($cx), (int) round($cy), (int) round(2 * $r), (int) round(2 * $r),
                (int) round($i * $step), (int) round(($i + 1) * $step), $color);
        }
        imagesetthickness($img, 1);
    }

    private function text(\GdImage $img, int $size, int $x, int $y, int $color, ?string $font, string $text, int $gdFont): void
    {
        if ($font) {
            imagettftext($img, $size, 0, $x, $y, $color, $font, $text);

            return;
        }
        $ascii = (string) (@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) ?: $text);
        imagestring($img, $gdFont, $x, max(0, $y - imagefontheight($gdFont)), $ascii, $color);
    }

    /**
     * El aviso a su tamaño objetivo: en un renglón si cabe; si no, partido por el guion. Solo se
     * encoge un poco (hasta MIN_SHRINK) para no partir de más; si aun así no cabe, cada parte se
     * reparte por palabras al tamaño objetivo (en una imagen de mastografía quedan tres renglones).
     * Legible antes que en pocos renglones.
     *
     * @return array{0: int, 1: list<string>}
     */
    private function fitWrapped(string $text, int $size, int $maxW, ?string $font): array
    {
        if (! $font) {
            return [$size, [$text]];
        }
        $parts = array_map('trim', explode('—', $text, 2));
        if (count($parts) === 2) {
            $parts[0] .= ' —';
        }
        // Primero el tamaño: a cada tamaño se prueba un renglón y luego dos. Así nunca gana un renglón
        // más chico sobre dos renglones más grandes.
        $min = max(11, (int) floor($size * self::MIN_SHRINK));
        for ($s = $size; $s >= $min; $s--) {
            foreach ([[$text], $parts] as $lines) {
                if (max(array_map(fn ($l) => $this->width($l, $s, $font), $lines)) <= $maxW) {
                    return [$s, $lines];
                }
            }
        }

        $lines = [];
        foreach ($parts as $part) {
            array_push($lines, ...$this->wrapWords($part, $size, $maxW, $font));
        }

        return [$size, $lines];
    }

    /**
     * Un dato del caso: en un renglón si cabe (encogiendo hasta MIN_SHRINK); si no, partido por
     * palabras a su tamaño. Ya no se recorta con «…»: el «no su caso» del final tiene que verse.
     *
     * @return list<array{0: int, 1: string}>
     */
    private function fitDetail(string $text, int $size, int $maxW, ?string $font): array
    {
        if (! $font) {
            return [[$size, $text]];
        }
        $min = max(9, (int) floor($size * self::MIN_SHRINK));
        for ($s = $size; $s >= $min; $s--) {
            if ($this->width($text, $s, $font) <= $maxW) {
                return [[$s, $text]];
            }
        }

        return array_map(fn ($l) => [$size, $l], $this->wrapWords($text, $size, $maxW, $font));
    }

    /** @return list<string> */
    private function wrapWords(string $text, int $size, int $maxW, string $font): array
    {
        $lines = [];
        $line = '';
        foreach (preg_split('/\s+/u', trim($text)) as $word) {
            $try = $line === '' ? $word : "{$line} {$word}";
            if ($line !== '' && $this->width($try, $size, $font) > $maxW) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $try;
            }
        }
        $lines[] = $line;

        return $lines;
    }

    private function width(string $text, int $size, string $font): int
    {
        $box = imagettfbbox($size, 0, $font, $text);

        return (int) abs($box[2] - $box[0]);
    }

    private function font(string $file): ?string
    {
        $path = resource_path('fonts/'.$file);

        return is_file($path) && function_exists('imagettftext') ? $path : null;
    }
}

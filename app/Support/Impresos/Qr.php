<?php

namespace App\Support\Impresos;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * QR de los impresos (bacon-qr-code, PHP puro: sin Imagick ni Chromium). SVG embebido como data URI,
 * que dompdf dibuja dentro del documento y el navegador muestra tal cual.
 */
final class Qr
{
    public static function svg(string $content, int $size = 220): string
    {
        return (new Writer(new ImageRenderer(new RendererStyle($size, 1), new SvgImageBackEnd())))->writeString($content);
    }

    public static function dataUri(string $content, int $size = 220): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode(self::svg($content, $size));
    }
}

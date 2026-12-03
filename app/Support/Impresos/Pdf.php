<?php

namespace App\Support\Impresos;

use Barryvdh\DomPDF\Facade\Pdf as PdfFacade;
use Barryvdh\DomPDF\PDF as PdfDocument;

/**
 * Arma los PDF de los impresos con dompdf y les estampa «Página X de Y» en cada hoja. dompdf solo
 * conoce el total de páginas al terminar de dibujar, así que el número no puede ir en el HTML: se
 * pinta sobre el lienzo, en la esquina inferior derecha, dentro del margen que deja el pie común
 * (resources/views/impresos/estilos.blade.php).
 */
final class Pdf
{
    /** Margen lateral de los impresos (48 px CSS = 36 pt). */
    public const SIDE_PT = 36;

    public static function fromView(string $view, array $data, string|array $paper = 'letter', string $orientation = 'portrait', bool $pageNumbers = true): PdfDocument
    {
        return self::prepare(PdfFacade::loadView($view, $data), $paper, $orientation, $pageNumbers);
    }

    public static function fromHtml(string $html, string|array $paper = 'letter', string $orientation = 'portrait', bool $pageNumbers = true): PdfDocument
    {
        return self::prepare(PdfFacade::loadHTML($html), $paper, $orientation, $pageNumbers);
    }

    private static function prepare(PdfDocument $pdf, string|array $paper, string $orientation, bool $pageNumbers): PdfDocument
    {
        $pdf->setPaper($paper, $orientation);
        if ($pageNumbers) {
            self::stampPageNumbers($pdf);
        }
        if (\App\Support\DemoLegend::enabled()) {
            self::stampDemo($pdf);
        }

        return $pdf;
    }

    /** Texto de la marca de agua de la red de demostración. */
    public const DEMO_WATERMARK = \App\Support\DemoLegend::PDF_WATERMARK;

    /**
     * Red de demostración (DEMO_RED): marca de agua diagonal y una línea al pie en CADA hoja de CUALQUIER impreso,
     * para que un PDF con la marca de un centro nunca circule como si fuera un documento auténtico.
     */
    private static function stampDemo(PdfDocument $pdf): void
    {
        $dompdf = $pdf->getDomPDF();
        if ($dompdf->getCanvas() === null) {
            $pdf->render(); // sin números de página todavía no se había dibujado
        }
        $correo = (string) config('demo.privacy_email', 'privacidad@exclie.com');
        $dompdf->getCanvas()->page_script(function ($pageNumber, $pageCount, $canvas, $fontMetrics) use ($correo) {
            $bold = $fontMetrics->getFont('Helvetica', 'bold');
            $regular = $fontMetrics->getFont('Helvetica');
            $w = $canvas->get_width();
            $h = $canvas->get_height();
            $text = self::DEMO_WATERMARK;
            // Tamaño para que el texto ocupe ~70 % de la diagonal de la hoja, sin salirse de los bordes.
            $size = 10.0 * (0.70 * sqrt($w * $w + $h * $h)) / max(1.0, $fontMetrics->getTextWidth($text, $bold, 10.0));
            $tw = $fontMetrics->getTextWidth($text, $bold, $size);
            $angle = -rad2deg(atan2($h, $w));
            $rad = deg2rad(-$angle);
            $canvas->set_opacity(0.16);
            $canvas->text($w / 2 - ($tw / 2) * cos($rad), $h / 2 + ($tw / 2) * sin($rad), $text, $bold, $size, [0.75, 0.08, 0.08], 0.0, 0.0, $angle);
            $canvas->set_opacity(1.0);
            $canvas->text(self::SIDE_PT, $h - 11, self::DEMO_WATERMARK.' · demo no oficial con datos ficticios · retiro del demo: '.$correo,
                $regular, 6.5, [0.7, 0.1, 0.1]);
        });
    }

    /** Dibuja y escribe «Página X de Y» en cada hoja; output()/stream() ya no vuelven a dibujar. */
    private static function stampPageNumbers(PdfDocument $pdf): void
    {
        $pdf->render();
        $dompdf = $pdf->getDomPDF();
        $canvas = $dompdf->getCanvas();
        $metrics = $dompdf->getFontMetrics();
        $font = $metrics->getFont('Helvetica');
        $size = 7;
        $width = $metrics->getTextWidth('Página 00 de 00', $font, $size);

        $canvas->page_text(
            $canvas->get_width() - self::SIDE_PT - $width,
            $canvas->get_height() - 20,
            'Página {PAGE_NUM} de {PAGE_COUNT}',
            $font,
            $size,
            [0.45, 0.47, 0.5],
        );
    }
}

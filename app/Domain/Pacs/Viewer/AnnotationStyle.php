<?php

declare(strict_types=1);

namespace App\Domain\Pacs\Viewer;

/**
 * Estilo de una anotación del visor: color, grosor de línea, tamaño y tipo de letra y «solo texto» (flecha
 * oculta). En el GSPS va en Line Style y Text Style (estándar) y, para recuperar el tamaño de letra, que DICOM no
 * tiene, también en la descripción del grupo gráfico con un formato legible.
 */
final class AnnotationStyle
{
    public const FONTS = [
        'sans' => ['Helvetica', 'sans-serif'],
        'serif' => ['Times', 'serif'],
        'mono' => ['Courier', 'monospace'],
    ];

    public function __construct(
        public readonly string $color = '#ffff00',
        public readonly float $lineWidth = 1.0,
        public readonly int $fontSize = 14,
        public readonly string $fontFamily = 'sans',
        public readonly bool $textOnly = false,
    ) {}

    /** @param  array<string, mixed>  $s  estilo del visor (exclieStyle) */
    public static function from(array $s): self
    {
        $color = is_string($s['color'] ?? null) && preg_match('/^#[0-9a-fA-F]{6}$/', $s['color']) ? strtolower($s['color']) : '#ffff00';
        $family = strtolower((string) ($s['fontFamily'] ?? 'sans'));
        $family = match (true) {
            str_contains($family, 'mono') || str_contains($family, 'menlo') || str_contains($family, 'courier') => 'mono',
            str_contains($family, 'serif') && ! str_contains($family, 'sans') => 'serif',
            str_contains($family, 'georgia') || str_contains($family, 'times') => 'serif',
            default => 'sans',
        };

        return new self(
            $color,
            max(0.5, min(10.0, (float) ($s['lineWidth'] ?? 1))),
            max(6, min(72, (int) ($s['fontSize'] ?? 14))),
            $family,
            filter_var($s['textOnly'] ?? false, FILTER_VALIDATE_BOOL),
        );
    }

    public function fontName(): string
    {
        return self::FONTS[$this->fontFamily][0];
    }

    public function cssFontName(): string
    {
        return self::FONTS[$this->fontFamily][1];
    }

    /** Texto de la descripción del grupo gráfico: «color=#ff3030; grosor=3; letra=22; tipo=mono; solo-texto=no». */
    public function describe(): string
    {
        return sprintf('color=%s; grosor=%s; letra=%d; tipo=%s; solo-texto=%s',
            $this->color, rtrim(rtrim(number_format($this->lineWidth, 2, '.', ''), '0'), '.'), $this->fontSize, $this->fontFamily, $this->textOnly ? 'si' : 'no');
    }

    /** Lee la descripción del grupo; lo que falte toma el color de la línea o del texto del objeto. */
    public static function parse(?string $text, ?string $fallbackColor = null): self
    {
        $kv = [];
        foreach (explode(';', (string) $text) as $part) {
            if (str_contains($part, '=')) {
                [$k, $v] = array_map('trim', explode('=', $part, 2));
                $kv[$k] = $v;
            }
        }
        $css = ['sans' => 'Helvetica Neue, Helvetica, Arial, sans-serif', 'serif' => 'Georgia, Times New Roman, serif', 'mono' => 'Menlo, Consolas, monospace'];

        return self::from([
            'color' => $kv['color'] ?? $fallbackColor ?? '#ffff00',
            'lineWidth' => $kv['grosor'] ?? 1,
            'fontSize' => $kv['letra'] ?? 14,
            'fontFamily' => $css[$kv['tipo'] ?? 'sans'] ?? 'sans',
            'textOnly' => ($kv['solo-texto'] ?? 'no') === 'si',
        ]);
    }

    /** @return array<string, mixed> el estilo como lo usa el visor */
    public function toViewer(): array
    {
        $css = ['sans' => 'Helvetica Neue, Helvetica, Arial, sans-serif', 'serif' => 'Georgia, Times New Roman, serif', 'mono' => 'Menlo, Consolas, monospace'];

        return ['color' => $this->color, 'lineWidth' => $this->lineWidth, 'fontSize' => $this->fontSize, 'fontFamily' => $css[$this->fontFamily], 'textOnly' => $this->textOnly];
    }
}

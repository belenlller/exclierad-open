<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Antes de decodificar con GD una imagen que mandó una persona, se lee su cabecera. GD reserva el lienzo
 * completo que declara la imagen, y la libgd externa (Homebrew) lo hace fuera de `memory_limit`: un PNG de 1 MB
 * que declara 20000x20000 dejaba un proceso de PHP-FPM en 2.5 GB (segunda revisión de seguridad 2.0). Lo que
 * pase de `medios.imagen_max_megapixeles` (40 por omisión, IMAGEN_MAX_MEGAPIXELES) se rechaza sin decodificar.
 *
 * Uso: `dimensions()` da null si no es una imagen de los tipos dados; `exceeds()` dice si pasa del tope.
 */
final class ImageGuard
{
    /**
     * Ancho y alto que declara la cabecera, o null si no es una imagen de los tipos dados (IMAGETYPE_*).
     *
     * @param  list<int>  $types
     * @return array{0: int, 1: int}|null
     */
    public static function dimensions(string $bytes, array $types): ?array
    {
        $info = @getimagesizefromstring($bytes);
        if ($info === false || ! in_array($info[2] ?? null, $types, true)) {
            return null;
        }
        [$w, $h] = [(int) ($info[0] ?? 0), (int) ($info[1] ?? 0)];

        return $w > 0 && $h > 0 ? [$w, $h] : null;
    }

    /** ¿Pasa del tope de píxeles? */
    public static function exceeds(int $width, int $height): bool
    {
        return $width * $height > self::maxMegapixels() * 1_000_000;
    }

    public static function maxMegapixels(): int
    {
        return max(1, (int) config('medios.imagen_max_megapixeles', 40));
    }

    public static function tooLargeMessage(): string
    {
        return 'La imagen pasa de '.self::maxMegapixels().' megapíxeles; redúcela antes de subirla.';
    }
}

<?php

namespace App\Support;

/**
 * Reserva de disco del servidor: lo que suben o arman los usuarios (importaciones, ZIP, discos, objetos del
 * visor) nunca deja el disco por debajo de `medios.min_free_mb`. El servidor comparte disco con otros sistemas:
 * si se llena, caen todos.
 */
final class DiskSpace
{
    /** Bytes libres que se reservan (no se usan para nada que pida un usuario). */
    public static function reserve(): int
    {
        return max(0, (int) config('medios.min_free_mb', 5120)) * 1024 * 1024;
    }

    /** ¿Caben $bytes más en el disco de $dir sin tocar la reserva? */
    public static function fits(string $dir, int $bytes = 0): bool
    {
        $probe = $dir;
        while (! is_dir($probe) && $probe !== dirname($probe)) {
            $probe = dirname($probe);
        }
        $free = @disk_free_space($probe);
        if ($free === false) {
            return false; // sin dato no se arriesga
        }

        return $free - max(0, $bytes) >= self::reserve();
    }

    /** @throws InsufficientDiskSpace */
    public static function ensure(string $dir, int $bytes = 0, string $message = 'El servidor no tiene espacio libre suficiente; intenta más tarde.'): void
    {
        if (! self::fits($dir, $bytes)) {
            throw new InsufficientDiskSpace($message);
        }
    }
}

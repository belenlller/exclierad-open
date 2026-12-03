<?php

namespace App\Support\Zip;

/**
 * Presupuesto de bytes que se pueden escribir en disco. Se cobra lo que de verdad se escribe, nunca lo que
 * declara el archivo (un ZIP puede decir que su entrada mide 1,000 bytes y traer 200 MB). Uno solo se
 * comparte entre todos los ZIP de una misma operación.
 */
final class ByteBudget
{
    private int $used = 0;

    public function __construct(public readonly int $limit, private readonly string $message = 'El ZIP descomprimido rebasa el tamaño permitido.') {}

    /** @throws ZipLimitExceeded */
    public function consume(int $bytes): void
    {
        $this->used += $bytes;
        if ($this->used > $this->limit) {
            throw new ZipLimitExceeded($this->message);
        }
    }

    public function used(): int
    {
        return $this->used;
    }

    public function remaining(): int
    {
        return max(0, $this->limit - $this->used);
    }
}

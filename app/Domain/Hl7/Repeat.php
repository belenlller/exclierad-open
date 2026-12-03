<?php

namespace App\Domain\Hl7;

/** Repeticiones de un campo para MessageBuilder. */
final class Repeat
{
    /** @var list<mixed> */
    public readonly array $items;

    public function __construct(mixed ...$items)
    {
        $this->items = array_values($items);
    }

    /** @param  iterable<mixed>  $items */
    public static function of(iterable $items): self
    {
        return new self(...(is_array($items) ? array_values($items) : iterator_to_array($items, false)));
    }
}

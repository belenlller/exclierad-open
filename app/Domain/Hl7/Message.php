<?php

namespace App\Domain\Hl7;

/**
 * Mensaje HL7 v2.x analizado. `get('PID-5.2')` lee texto llano por ruta (campo.componente.sub;
 * repetición con corchetes: `PID-3[2].1`). Los segmentos repetidos se recorren con segments().
 */
final class Message
{
    /** @param list<Segment> $segments */
    public function __construct(private readonly array $segments, public readonly Encoding $encoding) {}

    /** @return list<Segment> */
    public function all(): array
    {
        return $this->segments;
    }

    /** @return list<Segment> */
    public function segments(string $name): array
    {
        return array_values(array_filter($this->segments, fn (Segment $s) => $s->name === $name));
    }

    public function segment(string $name, int $index = 0): ?Segment
    {
        return $this->segments($name)[$index] ?? null;
    }

    public function get(string $path): string
    {
        if (! preg_match('/^([A-Z0-9]{3})-(\d+)(?:\[(\d+)\])?(?:\.(\d+))?(?:\.(\d+))?$/', $path, $m)) {
            throw new \InvalidArgumentException("Ruta HL7 inválida: {$path}");
        }
        $seg = $this->segment($m[1]);

        return $seg?->get((int) $m[2], (int) (($m[4] ?? '') ?: 1), (int) (($m[3] ?? '') ?: 1), (int) (($m[5] ?? '') ?: 1)) ?? '';
    }

    /** «ADT^A04», «ORM^O01»… (MSH-9.1 ^ MSH-9.2). */
    public function type(): string
    {
        return trim($this->get('MSH-9.1').'^'.$this->get('MSH-9.2'), '^');
    }

    public function controlId(): string
    {
        return $this->get('MSH-10');
    }

    public function version(): string
    {
        return $this->get('MSH-12.1');
    }

    /** Texto con segmentos separados por CR, como lo pide el estándar. */
    public function toString(): string
    {
        return implode("\r", array_map(fn (Segment $s) => $s->toString(), $this->segments))."\r";
    }
}

<?php

namespace App\Domain\Hl7;

/**
 * Un segmento ya separado en campos. Los campos se guardan tal como llegaron (con escapes); las
 * lecturas con get() devuelven texto llano. Numeración del estándar: PID-3 es field(3). En MSH,
 * MSH-1 es el separador de campo y MSH-2 los caracteres de codificación.
 */
final class Segment
{
    /** @param array<int, string> $fields  índice = número de campo HL7 */
    public function __construct(
        public readonly string $name,
        private array $fields,
        private readonly Encoding $encoding,
    ) {}

    /** Campo crudo (con repeticiones y escapes). */
    public function field(int $n): string
    {
        return $this->fields[$n] ?? '';
    }

    /** @return list<string> repeticiones crudas del campo */
    public function repetitions(int $n): array
    {
        $raw = $this->field($n);
        if ($raw === '') {
            return [];
        }
        if ($this->name === 'MSH' && $n <= 2) {
            return [$raw];
        }

        return explode($this->encoding->repetition, $raw);
    }

    /** Texto llano de campo.componente.subcomponente en la repetición $rep (1 = la primera). */
    public function get(int $field, int $component = 1, int $rep = 1, int $sub = 1): string
    {
        if ($this->name === 'MSH' && $field <= 2) {
            return $this->field($field);
        }
        $reps = $this->repetitions($field);
        $raw = $reps[$rep - 1] ?? '';

        return $this->encoding->unescape(self::part($raw, $this->encoding, $component, $sub));
    }

    /** @return list<array<int, string>> cada repetición como [componente => texto llano] (desde 1) */
    public function components(int $field): array
    {
        $out = [];
        foreach ($this->repetitions($field) as $raw) {
            $parts = explode($this->encoding->component, $raw);
            $row = [];
            foreach ($parts as $i => $p) {
                $row[$i + 1] = $this->encoding->unescape(explode($this->encoding->subcomponent, $p)[0]);
            }
            $out[] = $row;
        }

        return $out;
    }

    public static function part(string $raw, Encoding $enc, int $component, int $sub = 1): string
    {
        $c = explode($enc->component, $raw)[$component - 1] ?? '';

        return explode($enc->subcomponent, $c)[$sub - 1] ?? '';
    }

    public function count(): int
    {
        return $this->fields === [] ? 0 : max(array_keys($this->fields));
    }

    /** Segmento de vuelta a texto (sin el separador de segmento). */
    public function toString(): string
    {
        $max = $this->count();
        if ($this->name === 'MSH') {
            $parts = ['MSH', $this->encoding->characters()];
            for ($i = 3; $i <= $max; $i++) {
                $parts[] = $this->field($i);
            }

            return implode($this->encoding->field, $parts);
        }
        $parts = [$this->name];
        for ($i = 1; $i <= $max; $i++) {
            $parts[] = $this->field($i);
        }

        return implode($this->encoding->field, $parts);
    }
}

<?php

namespace App\Domain\Hl7;

/**
 * Generador de mensajes HL7 v2.x. Cada campo se da como:
 *  - string: texto llano (se escapa);
 *  - list: componentes; un componente que es list son subcomponentes;
 *  - Repeat: repeticiones (cada una string o list de componentes);
 *  - null: vacío.
 * Los segmentos se separan con CR, como pide el estándar.
 */
final class MessageBuilder
{
    /** @var list<string> */
    private array $lines = [];

    public function __construct(private readonly Encoding $enc = new Encoding) {}

    /**
     * @param  array<int, mixed>  $fields  índice = número de campo HL7 (1 = primero tras el nombre)
     */
    public function segment(string $name, array $fields): self
    {
        $max = $fields === [] ? 0 : max(array_keys($fields));
        if ($name === 'MSH') {
            // MSH-1 y MSH-2 son los delimitadores; el resto empieza en MSH-3.
            $parts = ['MSH', $this->enc->characters()];
            for ($i = 3; $i <= $max; $i++) {
                $parts[] = $this->field($fields[$i] ?? null);
            }
        } else {
            $parts = [$name];
            for ($i = 1; $i <= $max; $i++) {
                $parts[] = $this->field($fields[$i] ?? null);
            }
        }
        $this->lines[] = rtrim(implode($this->enc->field, $parts), $this->enc->field);

        return $this;
    }

    public function build(): string
    {
        return implode("\r", $this->lines)."\r";
    }

    public function message(): Message
    {
        return Parser::parse($this->build());
    }

    private function field(mixed $value): string
    {
        if ($value instanceof Repeat) {
            return implode($this->enc->repetition, array_map(fn ($v) => $this->field($v), $value->items));
        }

        return $this->components($value);
    }

    private function components(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (! is_array($value)) {
            return $this->enc->escape((string) $value);
        }
        $parts = array_map(function ($c) {
            if (is_array($c)) {
                return implode($this->enc->subcomponent, array_map(fn ($s) => $this->enc->escape((string) $s), $c));
            }

            return $c === null ? '' : $this->enc->escape((string) $c);
        }, array_values($value));

        return rtrim(implode($this->enc->component, $parts), $this->enc->component);
    }
}

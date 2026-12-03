<?php

namespace App\Domain\Hl7;

/**
 * Delimitadores de un mensaje HL7 v2.x (MSH-1 y MSH-2) y las secuencias de escape del estándar
 * (cap. 2.7: \F\ \S\ \T\ \R\ \E\, \X..\ hexadecimal y \.br\ salto de línea).
 */
final class Encoding
{
    public function __construct(
        public readonly string $field = '|',
        public readonly string $component = '^',
        public readonly string $repetition = '~',
        public readonly string $escape = '\\',
        public readonly string $subcomponent = '&',
    ) {}

    public static function default(): self
    {
        return new self;
    }

    /** Toma los delimitadores del arranque del MSH («MSH|^~\&|…»). */
    public static function fromMsh(string $msh): self
    {
        if (strlen($msh) < 8 || substr($msh, 0, 3) !== 'MSH') {
            throw new Hl7Exception('El mensaje no empieza con un segmento MSH.', 'AR', '100');
        }
        $field = $msh[3];
        $chars = substr($msh, 4, 4);
        // MSH-2 trae al menos 4 caracteres; si el cuarto es el separador de campo, faltan.
        if (strlen($chars) < 4 || str_contains($chars, $field)) {
            $chars = str_pad(explode($field, substr($msh, 4))[0], 4, '\\&');
        }

        return new self($field, $chars[0], $chars[1], $chars[2], $chars[3]);
    }

    /** Valor de MSH-2. */
    public function characters(): string
    {
        return $this->component.$this->repetition.$this->escape.$this->subcomponent;
    }

    /** Texto llano → texto seguro para un campo (escapa delimitadores y saltos de línea). */
    public function escape(string $text): string
    {
        $e = $this->escape;
        $map = [
            $e => $e.'E'.$e,
            $this->field => $e.'F'.$e,
            $this->component => $e.'S'.$e,
            $this->subcomponent => $e.'T'.$e,
            $this->repetition => $e.'R'.$e,
            "\r\n" => $e.'.br'.$e,
            "\r" => $e.'.br'.$e,
            "\n" => $e.'.br'.$e,
        ];

        return strtr($text, $map);
    }

    /** Texto de un campo → texto llano. Secuencias desconocidas se dejan tal cual. */
    public function unescape(string $value): string
    {
        $e = $this->escape;
        if ($e === '' || ! str_contains($value, $e)) {
            return $value;
        }
        $q = preg_quote($e, '/');

        return (string) preg_replace_callback('/'.$q.'([^'.$q.']*)'.$q.'/', function (array $m) use ($e) {
            $seq = $m[1];

            return match (true) {
                $seq === 'F' => $this->field,
                $seq === 'S' => $this->component,
                $seq === 'T' => $this->subcomponent,
                $seq === 'R' => $this->repetition,
                $seq === 'E' => $e,
                $seq === '.br' => "\n",
                (bool) preg_match('/^X([0-9A-Fa-f]{2})+$/', $seq) => (string) hex2bin(substr($seq, 1)),
                // Resaltado (\H\ \N\) y demás formato: se quita.
                in_array($seq, ['H', 'N'], true) => '',
                default => $m[0],
            };
        }, $value);
    }
}

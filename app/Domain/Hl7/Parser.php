<?php

namespace App\Domain\Hl7;

/**
 * Analizador de mensajes HL7 v2.x en codificación ER7 (la de barras). Acepta segmentos separados por
 * CR (estándar), LF o CRLF, y toma los delimitadores del propio MSH.
 */
final class Parser
{
    public static function parse(string $text): Message
    {
        // Quita BOM y espacios en los bordes; los separadores de segmento se normalizan a CR.
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        $text = trim(str_replace(["\r\n", "\n"], "\r", $text), "\r \t\0");
        if ($text === '') {
            throw new Hl7Exception('Mensaje vacío.', 'AR', '100');
        }
        $lines = array_values(array_filter(explode("\r", $text), fn ($l) => trim($l) !== ''));
        $enc = Encoding::fromMsh($lines[0]);

        $segments = [];
        foreach ($lines as $line) {
            $parts = explode($enc->field, $line);
            $name = strtoupper(trim($parts[0]));
            if (! preg_match('/^[A-Z][A-Z0-9]{2}$/', $name)) {
                throw new Hl7Exception("Segmento con nombre inválido: «{$name}».", 'AR', '100');
            }
            $fields = [];
            if ($name === 'MSH') {
                $fields[1] = $enc->field;
                $fields[2] = $parts[1] ?? $enc->characters();
                for ($i = 2, $n = count($parts); $i < $n; $i++) {
                    $fields[$i + 1] = $parts[$i];
                }
            } else {
                for ($i = 1, $n = count($parts); $i < $n; $i++) {
                    $fields[$i] = $parts[$i];
                }
            }
            $segments[] = new Segment($name, $fields, $enc);
        }

        if ($segments[0]->name !== 'MSH') {
            throw new Hl7Exception('El mensaje no empieza con un segmento MSH.', 'AR', '100');
        }

        return new Message($segments, $enc);
    }
}

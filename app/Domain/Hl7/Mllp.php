<?php

namespace App\Domain\Hl7;

/**
 * Marco MLLP (HL7 v2 sobre TCP): <VT> mensaje <FS><CR>. Separa marcos de un búfer de entrada que
 * puede traer medio mensaje o varios a la vez.
 */
final class Mllp
{
    public const START = "\x0B";

    public const END = "\x1C\x0D";

    public static function frame(string $message): string
    {
        return self::START.$message.self::END;
    }

    /**
     * Saca los mensajes completos del búfer y deja en él lo que falte por llegar.
     * Lo que haya antes de un <VT> (basura entre marcos) se descarta.
     *
     * @return list<string>
     */
    public static function extract(string &$buffer): array
    {
        $out = [];
        while (true) {
            $start = strpos($buffer, self::START);
            if ($start === false) {
                $buffer = '';

                return $out;
            }
            $end = strpos($buffer, self::END, $start + 1);
            if ($end === false) {
                $buffer = substr($buffer, $start);

                return $out;
            }
            $out[] = substr($buffer, $start + 1, $end - $start - 1);
            $buffer = substr($buffer, $end + 2);
        }
    }
}

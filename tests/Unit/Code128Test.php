<?php

namespace Tests\Unit;

use App\Support\Code128;
use PHPUnit\Framework\TestCase;

/**
 * El código de barras de la tarjeta (Code 128) se genera sin dependencias: la tabla de símbolos
 * se vigila con las reglas estructurales de la norma.
 */
class Code128Test extends TestCase
{
    public function test_la_tabla_de_simbolos_cumple_la_norma(): void
    {
        $this->assertCount(107, Code128::PATTERNS);
        $this->assertCount(107, array_unique(Code128::PATTERNS));

        foreach (Code128::PATTERNS as $value => $pattern) {
            $widths = array_map('intval', str_split($pattern));
            $expected = $value === 106 ? 13 : 11;
            $this->assertSame($expected, array_sum($widths), "Símbolo {$value}: módulos");
            // Barras en posiciones pares; su suma es par en todos los símbolos de datos.
            $bars = $widths[0] + $widths[2] + $widths[4];
            if ($value !== 106) {
                $this->assertSame(0, $bars % 2, "Símbolo {$value}: paridad de barras");
            }
        }
    }

    public function test_subconjunto_c_para_numeros_pares_y_b_para_lo_demas(): void
    {
        // "1234" → Start C (105), 12, 34, verificador (105 + 12·1 + 34·2) mod 103 = 82, Stop.
        $this->assertSame([105, 12, 34, 82, 106], Code128::values('1234'));

        // "123" (longitud impar) → Start B (104), '1'=17, '2'=18, '3'=19.
        $checksum = (104 + 17 * 1 + 18 * 2 + 19 * 3) % 103;
        $this->assertSame([104, 17, 18, 19, $checksum, 106], Code128::values('123'));

        $svg = Code128::svg('1234');
        $this->assertStringStartsWith('<svg', $svg);
        $this->assertStringContainsString('aria-label="1234"', $svg);
    }
}

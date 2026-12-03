<?php

namespace Tests\Unit;

use App\Domain\Identity\Services\CurpService;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

class CurpServiceTest extends TestCase
{
    private CurpService $curp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->curp = new CurpService();
    }

    public function test_check_digit_matches_official_example(): void
    {
        // Ejemplo canónico de la documentación RENAPO.
        $this->assertSame(4, $this->curp->checkDigit('HEGG560427MVZRRL0'));
    }

    public function test_structural_validation(): void
    {
        $this->assertTrue($this->curp->isStructurallyValid('HEGG560427MVZRRL04'));
        $this->assertTrue($this->curp->isStructurallyValid('MARR890420HDFRML05'));
        // Dígito verificador equivocado.
        $this->assertFalse($this->curp->isStructurallyValid('HEGG560427MVZRRL05'));
        // Formato inválido.
        $this->assertFalse($this->curp->isStructurallyValid('NO-ES-CURP'));
    }

    public function test_generate_base_basic(): void
    {
        // Género del sistema: 'M' = Masculino (hombre) → CURP posición 11 = 'H'.
        $base = $this->curp->generateBase(
            'JUAN', 'PEREZ', 'GOMEZ', Carbon::parse('1990-01-15'), 'M', 'CHIHUAHUA'
        );
        $this->assertSame('PEGJ900115HCHRMN', $base);
    }

    public function test_jose_maria_rule_uses_second_name(): void
    {
        // Género del sistema: 'F' = Femenino (mujer) → CURP posición 11 = 'M'.
        $base = $this->curp->generateBase(
            'MARIA GUADALUPE', 'PEREZ', 'GOMEZ', Carbon::parse('1990-01-15'), 'F', 'CHIHUAHUA'
        );
        // Inicial del nombre = G (GUADALUPE), no M (MARIA).
        $this->assertSame('PEGG', substr($base, 0, 4));
        $this->assertSame('M', substr($base, 10, 1)); // sexo mujer
    }

    public function test_inconvenient_word_is_censored(): void
    {
        // PEREZ(P,E) + NAVA(N) + ENRIQUE(E) = "PENE" → 2ª letra a X.
        $base = $this->curp->generateBase(
            'ENRIQUE', 'PEREZ', 'NAVA', Carbon::parse('1980-06-26'), 'M', 'CHIHUAHUA'
        );
        $this->assertSame('PXNE', substr($base, 0, 4));
        $this->assertSame('H', substr($base, 10, 1)); // sexo hombre
    }

    public function test_particles_are_stripped(): void
    {
        // Apellido "DE LA CRUZ" → se ignora "DE LA", inicia en CRUZ.
        $base = $this->curp->generateBase(
            'PEDRO', 'DE LA CRUZ', 'LOPEZ', Carbon::parse('1975-03-10'), 'M', 'CHIHUAHUA'
        );
        $this->assertSame('C', substr($base, 0, 1));
    }
}

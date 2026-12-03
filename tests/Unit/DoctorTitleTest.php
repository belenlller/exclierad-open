<?php

namespace Tests\Unit;

use App\Support\DoctorTitle;
use PHPUnit\Framework\TestCase;

/** Carta al médico y correos: sin «Dr(a). Dr. …» (inventario del demo, 2026-11-23). Nombres ficticios. */
class DoctorTitleTest extends TestCase
{
    public function test_no_repite_el_titulo(): void
    {
        $this->assertSame('Dr. Ejemplo Ficticio', DoctorTitle::address('Dr. Ejemplo Ficticio'));
        $this->assertSame('Dra. Ejemplo Ficticia', DoctorTitle::address('Dra. Ejemplo Ficticia'));
        $this->assertSame('Dr(a). Ejemplo', DoctorTitle::address('Dr(a). Ejemplo'));
        $this->assertSame('dr Ejemplo', DoctorTitle::address('dr Ejemplo'));
        $this->assertSame('Doctora Ejemplo', DoctorTitle::address('Doctora Ejemplo'));
    }

    public function test_antepone_el_titulo_si_falta(): void
    {
        $this->assertSame('Dr(a). Ejemplo Ficticio', DoctorTitle::address('Ejemplo Ficticio'));
        // Un apellido que empieza con «Dra…» no es título.
        $this->assertSame('Dr(a). Drago Ficticio', DoctorTitle::address('Drago Ficticio'));
        $this->assertSame('', DoctorTitle::address('  '));
        $this->assertSame('', DoctorTitle::address(null));
    }
}

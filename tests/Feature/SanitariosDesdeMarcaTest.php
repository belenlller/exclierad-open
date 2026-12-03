<?php

namespace Tests\Feature;

use App\Console\Commands\SanitariosDesdeMarca;
use App\Models\AuditLog;
use App\Models\Branch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * BX-23: los datos sanitarios de la marca pasan a la fila de la sede principal cuando está vacía, para que
 * haya un solo origen (Configuración › Empresa, el PDF y el aviso de vencimiento). Nunca pisa lo capturado,
 * no toca otras sedes y deja las vigencias sin fecha. Todo ficticio.
 */
class SanitariosDesdeMarcaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'brand.sanitary_license' => '00 RX 00 000 000',
            'brand.sanitary_responsible' => 'Dra. Responsable de la Marca',
            'brand.sanitary_responsible_specialty' => 'Especialidad de la Marca',
            'brand.sanitary_responsible_license' => '1111111',
            'brand.sanitary_responsible_specialty_license' => '2222222',
        ]);
    }

    public function test_copia_la_marca_a_la_matriz_vacia_una_sola_vez(): void
    {
        $main = Branch::create(['name' => 'Matriz ficticia', 'is_main' => true]);
        $other = Branch::create(['name' => 'Sede ficticia', 'is_main' => false]);

        $this->artisan('rad:sanitarios-desde-marca')->assertSuccessful();

        $main->refresh();
        $this->assertSame('00 RX 00 000 000', $main->sanitary_license);
        $this->assertSame('licencia', $main->sanitary_license_kind);
        $this->assertSame('Dra. Responsable de la Marca', $main->sanitary_responsible);
        $this->assertSame('Especialidad de la Marca', $main->sanitary_responsible_specialty);
        $this->assertSame('1111111', $main->sanitary_responsible_license);
        $this->assertSame('2222222', $main->sanitary_responsible_specialty_license);
        $this->assertNull($main->sanitary_license_expires_at);
        $this->assertNull($main->sanitary_responsible_notice_expires_at);
        $this->assertFalse($other->fresh()->hasOwnSanitaryData());

        // Idempotente: la segunda corrida no cambia nada ni deja otra bitácora.
        config(['brand.sanitary_license' => 'OTRA-LICENCIA']);
        $this->artisan('rad:sanitarios-desde-marca')->assertSuccessful();
        $this->assertSame('00 RX 00 000 000', $main->fresh()->sanitary_license);
        $this->assertSame(1, AuditLog::where('action', SanitariosDesdeMarca::ACTION)->count());
    }

    public function test_no_pisa_lo_capturado_ni_escribe_en_simulacion(): void
    {
        $main = Branch::create(['name' => 'Matriz ficticia', 'is_main' => true,
            'sanitary_responsible' => 'Dr. Capturado Ficticio']);
        $this->artisan('rad:sanitarios-desde-marca')->assertSuccessful();
        $this->assertSame('Dr. Capturado Ficticio', $main->fresh()->sanitary_responsible);
        $this->assertNull($main->fresh()->sanitary_license);

        $vacia = Branch::create(['name' => 'Otra matriz', 'is_main' => false]);
        $main->update(['is_main' => false, 'sanitary_responsible' => null]);
        $vacia->update(['is_main' => true]);
        $this->artisan('rad:sanitarios-desde-marca', ['--dry-run' => true])->assertSuccessful();
        $this->assertFalse(Branch::where('is_main', true)->sole()->hasOwnSanitaryData());
        $this->assertSame(0, AuditLog::where('action', SanitariosDesdeMarca::ACTION)->count());
    }
}

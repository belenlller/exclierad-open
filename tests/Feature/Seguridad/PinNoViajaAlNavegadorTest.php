<?php

namespace Tests\Feature\Seguridad;

use App\Enums\UserRole;
use App\Models\IncomeEntry;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-11-23. El PIN del personal autoriza descuentos mayores al 10 % (el de un
 * Administrador) y la cancelación de cobros (el de un supervisor de caja). Antes viajaba completo al
 * navegador: en Catálogos, a la Capturista y al Administrativo (todas las cuentas, incluido el
 * Administrador), y en Finanzas, dentro de cada ingreso (el usuario completo). Datos ficticios.
 */
class PinNoViajaAlNavegadorTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Setting::flushCache();
    }

    public function test_catalogos_no_manda_el_pin_ni_el_correo_de_las_cuentas(): void
    {
        $admin = $this->staff(UserRole::ADMIN, $this->main);
        $admin->forceFill(['pin' => '4821', 'professional_id' => 'CED-0001'])->save();
        $administrativo = $this->staff(UserRole::ADMINISTRATIVO, $this->main);
        $administrativo->forceFill(['pin' => '9364'])->save();
        $capturista = $this->staff(UserRole::CAPTURISTA, $this->main);
        $capturista->forceFill(['pin' => '1597'])->save();

        foreach ([$capturista, $administrativo] as $viewer) {
            $res = $this->actingAs($viewer)->get('/catalogs')->assertOk();
            $users = $res->viewData('page')['props']['users'];
            $this->assertNotEmpty($users);
            $row = collect($users)->firstWhere('id', $admin->id);
            // Lo que usa la pantalla (vincular personal quirúrgico a una cuenta) sigue ahí.
            $this->assertSame($admin->name, $row['name']);
            $this->assertSame('CED-0001', $row['professional_id']);
            foreach ($users as $u) {
                $this->assertArrayNotHasKey('pin', $u);
                $this->assertArrayNotHasKey('email', $u);
            }
            $this->assertStringNotContainsString('4821', (string) $res->getContent());
        }
    }

    public function test_finanzas_no_manda_el_pin_de_quien_registro_el_ingreso(): void
    {
        $admin = $this->staff(UserRole::ADMIN, $this->main);
        $cajera = $this->staff(UserRole::RECEPCION, $this->main);
        $cajera->forceFill(['pin' => '7351'])->save();
        IncomeEntry::create([
            'branch_id' => $this->main->id, 'user_id' => $cajera->id, 'amount' => 100,
            'concept' => 'Ingreso de prueba', 'type' => 'otro', 'entry_date' => now(),
        ]);

        $res = $this->actingAs($admin)->get('/finances')->assertOk();

        $this->assertStringNotContainsString('"pin"', (string) $res->getContent());
        $this->assertStringNotContainsString('7351', (string) $res->getContent());
    }

    public function test_el_pin_no_se_serializa_con_el_usuario(): void
    {
        $user = $this->staff(UserRole::RECEPCION, $this->main);
        $user->forceFill(['pin' => '2468'])->save();

        $this->assertArrayNotHasKey('pin', $user->fresh()->toArray());
        // El servidor lo sigue leyendo para identificar al aprobador.
        $this->assertSame('2468', $user->fresh()->pin);
    }
}

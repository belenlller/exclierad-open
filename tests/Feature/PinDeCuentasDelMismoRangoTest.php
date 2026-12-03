<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * PIN de cuentas del mismo rango (segunda revisión independiente, 29-nov-2026). Un Administrativo cambiaba el
 * PIN de otro Administrativo y con él autorizaba cancelaciones a su nombre; y el aviso «Este PIN ya está
 * asignado a otro usuario» servía para ir probando qué PIN existen. Ahora: salvo el Administrador, nadie
 * cambia el PIN de otra cuenta de rango igual o mayor (el propio sí); el aviso es genérico y hay límite de
 * intentos. Todo ficticio.
 */
class PinDeCuentasDelMismoRangoTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private function conPin(UserRole $rol, string $pin): User
    {
        $u = $this->staff($rol, $this->main);
        $u->forceFill(['pin' => $pin])->save();

        return $u;
    }

    public function test_un_administrativo_no_cambia_el_pin_de_otro_administrativo(): void
    {
        $a = $this->conPin(UserRole::ADMINISTRATIVO, '1111');
        $b = $this->conPin(UserRole::ADMINISTRATIVO, '2222');

        $this->actingAs($a)->post("/catalogs/users/{$b->id}/pin", ['pin' => '3333'])->assertForbidden();
        $this->assertSame('2222', $b->fresh()->pin);
    }

    public function test_el_propio_pin_y_el_de_un_rango_menor_si(): void
    {
        $a = $this->conPin(UserRole::ADMINISTRATIVO, '1111');
        $recepcion = $this->conPin(UserRole::RECEPCION, '2222');
        $admin = $this->conPin(UserRole::ADMIN, '9999');
        $otro = $this->conPin(UserRole::ADMINISTRATIVO, '4444');

        $this->actingAs($a)->post("/catalogs/users/{$a->id}/pin", ['pin' => '5555'])->assertSessionHasNoErrors();
        $this->actingAs($a)->post("/catalogs/users/{$recepcion->id}/pin", ['pin' => '6666'])->assertSessionHasNoErrors();
        // El Administrador sí cambia el PIN de un Administrativo.
        $this->actingAs($admin)->post("/catalogs/users/{$otro->id}/pin", ['pin' => '7777'])->assertSessionHasNoErrors();

        $this->assertSame('5555', $a->fresh()->pin);
        $this->assertSame('6666', $recepcion->fresh()->pin);
        $this->assertSame('7777', $otro->fresh()->pin);
    }

    public function test_sin_permiso_sobre_la_cuenta_no_se_sabe_si_el_pin_esta_ocupado(): void
    {
        $a = $this->conPin(UserRole::ADMINISTRATIVO, '1111');
        $b = $this->conPin(UserRole::ADMINISTRATIVO, '2222');
        $this->conPin(UserRole::RECEPCION, '8888');

        // Antes respondía «ya está asignado» sin revisar permisos; ahora el permiso va primero.
        $this->actingAs($a)->post("/catalogs/users/{$b->id}/pin", ['pin' => '8888'])->assertForbidden();
    }

    public function test_el_pin_ocupado_da_un_mensaje_generico_y_hay_limite_de_intentos(): void
    {
        $a = $this->conPin(UserRole::ADMINISTRATIVO, '1111');
        $recepcion = $this->conPin(UserRole::RECEPCION, '2222');
        $this->conPin(UserRole::TECNICO, '8888');

        $r = $this->actingAs($a)->from('/catalogs')->post("/catalogs/users/{$recepcion->id}/pin", ['pin' => '8888']);
        $r->assertSessionHasErrors('pin');
        $mensaje = session('errors')->first('pin');
        $this->assertStringNotContainsString('asignado', $mensaje);
        $this->assertStringNotContainsString('otro usuario', $mensaje);

        // Tres PIN ocupados en la hora y el siguiente intento, aunque el PIN esté libre, ya no pasa.
        $this->actingAs($a)->post("/catalogs/users/{$recepcion->id}/pin", ['pin' => '8888']);
        $this->actingAs($a)->post("/catalogs/users/{$recepcion->id}/pin", ['pin' => '1111']);
        $this->actingAs($a)->post("/catalogs/users/{$recepcion->id}/pin", ['pin' => '4321'])->assertSessionHasErrors('pin');
        $this->assertSame('2222', $recepcion->fresh()->pin);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Patient;
use App\Models\PatientUser;
use App\Models\PatientUserChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\Feature\Concerns\OpensResultPortal;
use Tests\TestCase;

/**
 * «Crear mi cuenta» hace el mismo trabajo con un correo nuevo que con uno que ya tiene cuenta (revisión
 * independiente del 29-nov-2026, H4). Con contraseña, el correo nuevo calculaba dos hash (la contraseña
 * y el código) y el existente uno: el tiempo de respuesta (480 ms contra 240 ms) delataba si el correo
 * tenía cuenta, aunque la respuesta fuera la misma.
 */
class PortalMismoTrabajoConOSinCuentaTest extends TestCase
{
    use BuildsPortalFixtures;
    use OpensResultPortal;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalFixtures();
    }

    /** Cuenta cuántas veces se calcula un hash, sin cambiar lo que devuelve. */
    private function contarHashes(callable $paso): int
    {
        $real = Hash::getFacadeRoot();
        $contador = new class($real) implements \Illuminate\Contracts\Hashing\Hasher
        {
            public int $veces = 0;

            public function __construct(private $real) {}

            public function make(#[\SensitiveParameter] $value, array $options = [])
            {
                $this->veces++;

                return $this->real->make($value, $options);
            }

            public function info($hashedValue)
            {
                return $this->real->info($hashedValue);
            }

            public function check(#[\SensitiveParameter] $value, $hashedValue, array $options = [])
            {
                return $this->real->check($value, $hashedValue, $options);
            }

            public function needsRehash($hashedValue, array $options = [])
            {
                return $this->real->needsRehash($hashedValue, $options);
            }

            public function __call($metodo, $argumentos)
            {
                return $this->real->{$metodo}(...$argumentos);
            }
        };
        Hash::swap($contador);
        try {
            $paso();
        } finally {
            Hash::swap($real);
        }

        return $contador->veces;
    }

    private function reclamar(string $correo): void
    {
        $p = $this->patient();
        $this->flushSession();
        $this->withSession($this->portalSessionFor($this->study($p)))
            ->post('/portal/crear-cuenta', [
                'email' => $correo, 'password' => 'clave-de-prueba-1', 'password_confirmation' => 'clave-de-prueba-1',
            ])->assertRedirect(route('portal.login'));
    }

    public function test_con_contrasena_el_correo_nuevo_y_el_existente_calculan_los_mismos_hash(): void
    {
        $cuenta = PatientUser::create(['name' => 'Existente']);
        PatientUserChannel::create([
            'patient_user_id' => $cuenta->id, 'type' => 'email', 'value' => 'existente@ejemplo.test',
            'verified_at' => now(), 'is_primary' => true,
        ]);

        $conCuenta = $this->contarHashes(fn () => $this->reclamar('existente@ejemplo.test'));
        $sinCuenta = $this->contarHashes(fn () => $this->reclamar('nuevo@ejemplo.test'));

        $this->assertSame($sinCuenta, $conCuenta, 'Los dos caminos deben hacer el mismo trabajo.');
    }
}

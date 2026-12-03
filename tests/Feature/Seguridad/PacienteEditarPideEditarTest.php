<?php

namespace Tests\Feature\Seguridad;

use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\RoleViewSetting;
use App\Models\User;
use App\Models\UserViewOverride;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Revisión de seguridad 2026-12-05. `patients.store` da de alta y, con `id`, modifica el expediente, y la ruta solo
 * pedía `cap:menu.pacientes,crear`. A quien Configuración le quitó «editar» en Pacientes (la pantalla le oculta el
 * botón «Editar») le bastaba mandar el `id` para cambiar nombre, fecha de nacimiento (segundo factor del portal) o
 * teléfono de cualquier expediente. Ahora, con `id`, también se pide `editar`, antes de validar, para no confirmar
 * si el `id` existe. Datos ficticios.
 */
class PacienteEditarPideEditarTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role): User
    {
        return User::create([
            'name' => 'Usuario '.$role->name, 'email' => strtolower($role->name).uniqid().'@test.local',
            'password' => bcrypt('secret'), 'role' => $role->value,
        ]);
    }

    private function sinEditar(User $user): User
    {
        UserViewOverride::create(['user_id' => $user->id, 'view_key' => 'menu.pacientes', 'capability' => 'editar', 'enabled' => false]);

        return $user;
    }

    private function expediente(): Patient
    {
        return Patient::create([
            'first_name' => 'Original', 'paternal_last_name' => 'Ficticio', 'gender' => 'F', 'birth_date' => '1985-03-03',
            'state' => 'NO ESPECIFICADO', 'municipality' => 'NO ESPECIFICADO', 'phone_primary' => '5500000001',
        ]);
    }

    /** @return array<string, mixed> */
    private function formulario(array $extra = []): array
    {
        return array_merge([
            'first_name' => 'Cambiado', 'paternal_last_name' => 'Ficticio', 'gender' => 'F', 'birth_date' => '2001-01-01',
            'state' => 'NO ESPECIFICADO', 'municipality' => 'NO ESPECIFICADO', 'phone_primary' => '5599999999',
            'duplicate_confirmed' => true,
        ], $extra);
    }

    private function assertSinCambios(Patient $patient): void
    {
        $fresh = $patient->fresh();
        $this->assertSame('Original', $fresh->first_name);
        $this->assertSame('1985-03-03', $fresh->birth_date->format('Y-m-d'));
        $this->assertSame('5500000001', $fresh->phone_primary);
    }

    public function test_sin_editar_por_override_no_modifica_un_expediente(): void
    {
        $recepcion = $this->sinEditar($this->user(UserRole::RECEPCION));
        $patient = $this->expediente();

        $this->actingAs($recepcion)->post('/patients', $this->formulario(['id' => $patient->id]))->assertForbidden();

        $this->assertSinCambios($patient);
    }

    public function test_sin_editar_por_plantilla_del_rol_tampoco(): void
    {
        RoleViewSetting::create(['role' => UserRole::TECNICO->value, 'view_key' => 'menu.pacientes', 'capability' => 'editar', 'enabled' => false]);
        $tecnico = $this->user(UserRole::TECNICO);
        $patient = $this->expediente();

        $this->actingAs($tecnico)->postJson('/patients', $this->formulario(['id' => $patient->id]))->assertForbidden();

        $this->assertSinCambios($patient);
    }

    public function test_sin_editar_un_id_inexistente_da_403_y_no_confirma_si_existe(): void
    {
        $recepcion = $this->sinEditar($this->user(UserRole::RECEPCION));

        // Antes respondía 422 («id» no existe) o redirigía: la respuesta decía si el expediente existía.
        $this->actingAs($recepcion)->postJson('/patients', $this->formulario(['id' => 999999]))->assertForbidden();
    }

    public function test_sin_editar_sigue_dando_de_alta(): void
    {
        $recepcion = $this->sinEditar($this->user(UserRole::RECEPCION));

        $this->actingAs($recepcion)->post('/patients', $this->formulario(['first_name' => 'Alta Nueva', 'id' => null]))
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(1, Patient::where('first_name', 'Alta Nueva')->count());
    }

    public function test_con_editar_recepcion_tecnico_y_administracion_siguen_modificando(): void
    {
        foreach ([UserRole::RECEPCION, UserRole::TECNICO, UserRole::ADMINISTRATIVO, UserRole::ADMIN] as $role) {
            $patient = $this->expediente();

            $this->actingAs($this->user($role))->post('/patients', $this->formulario(['id' => $patient->id]))
                ->assertSessionHasNoErrors()->assertRedirect();

            $this->assertSame('Cambiado', $patient->fresh()->first_name, $role->name);
            $this->assertSame('2001-01-01', $patient->fresh()->birth_date->format('Y-m-d'), $role->name);
        }
    }
}

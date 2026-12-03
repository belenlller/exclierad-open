<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * Permisos por rol: los Gates de AppServiceProvider son la
 * ÚNICA fuente de verdad de la autorización por perfil. El PIN es solo identificador de
 * cobrador, NO control de acceso. Este test blinda la matriz rol×gate para que un cambio
 * en la definición de un Gate no abra silenciosamente un módulo restringido a un rol de
 * bajo privilegio (p. ej. que Recepción termine viendo Finanzas o aprobando estudios).
 *
 * Cuarto corte de M-002 (metas de auditoría del proyecto): "un test de permisos por rol".
 * La matriz refleja app/Providers/AppServiceProvider.php::defineGates() (main).
 */
class RolePermissionsTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(UserRole $role): User
    {
        // La tabla users del sistema no usa email_verified_at, así que no dependemos del
        // UserFactory por defecto: creamos con campos explícitos (mismo patrón que el
        // resto de la suite de dominio).
        $branch = Branch::firstOrCreate(['name' => 'Matriz']);

        return User::create([
            'name' => 'Usuario '.$role->name,
            'email' => strtolower($role->name).'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role->value,
            'branch_id' => $branch->id,
        ]);
    }

    /** @return array<string,bool> ['gate' => permitido] para el usuario dado. */
    private function gateMap(User $user, array $gates): array
    {
        $map = [];
        foreach ($gates as $gate) {
            $map[$gate] = Gate::forUser($user)->allows($gate);
        }

        return $map;
    }

    public function test_admin_puede_con_todos_los_gates_sensibles(): void
    {
        $admin = $this->userWithRole(UserRole::ADMIN);

        $map = $this->gateMap($admin, [
            'es-admin', 'gestionar-catalogos', 'ver-finanzas', 'ver-reportes',
            'cobrar', 'ver-interpretaciones',
        ]);

        foreach ($map as $gate => $allowed) {
            $this->assertTrue($allowed, "El admin debería poder «{$gate}».");
        }

        // El ADMIN no es médico, pero DEBE poder evaluar todos los flujos (incl. escribir/aprobar
        // interpretaciones) — decisión de producto para operación/pruebas. El gate lo incluye.
        $this->assertTrue(Gate::forUser($admin)->allows('aprobar-interpretacion'));
        $this->assertTrue(Gate::forUser($admin)->allows('escribir-interpretacion'));
    }

    public function test_recepcion_cobra_y_ve_worklist_pero_no_finanzas_ni_aprueba(): void
    {
        $recepcion = $this->userWithRole(UserRole::RECEPCION);

        // Puede lo operativo de mostrador.
        $this->assertTrue(Gate::forUser($recepcion)->allows('cobrar'));
        $this->assertTrue(Gate::forUser($recepcion)->allows('ver-worklist'));
        $this->assertTrue(Gate::forUser($recepcion)->allows('ver-pacientes'));

        // NO puede lo administrativo/clínico ni el consolidado de sucursales.
        $this->assertFalse(Gate::forUser($recepcion)->allows('ver-finanzas'));
        $this->assertFalse(Gate::forUser($recepcion)->allows('gestionar-catalogos'));
        $this->assertFalse(Gate::forUser($recepcion)->allows('aprobar-interpretacion'));
        $this->assertFalse(Gate::forUser($recepcion)->allows('ver-interpretaciones'));
        $this->assertFalse(Gate::forUser($recepcion)->allows('ver-todas-sucursales'));
        $this->assertFalse(Gate::forUser($recepcion)->allows('es-admin'));
    }

    public function test_medico_escribe_y_aprueba_interpretaciones_pero_no_cobra(): void
    {
        $medico = $this->userWithRole(UserRole::MEDICO);

        $this->assertTrue(Gate::forUser($medico)->allows('escribir-interpretacion'));
        $this->assertTrue(Gate::forUser($medico)->allows('aprobar-interpretacion'));
        $this->assertTrue(Gate::forUser($medico)->allows('ver-interpretaciones'));
        $this->assertTrue(Gate::forUser($medico)->allows('escribir-nota-clinica'));

        // El médico NO cobra, NO gestiona catálogos y NO opera la worklist de mostrador: la consulta en
        // solo lectura, como en el sistema anterior (PA-13).
        $this->assertFalse(Gate::forUser($medico)->allows('cobrar'));
        $this->assertFalse(Gate::forUser($medico)->allows('gestionar-catalogos'));
        $this->assertTrue(Gate::forUser($medico)->allows('ver-worklist'));
        $this->assertFalse(Gate::forUser($medico)->allows('operar-worklist'));
        $this->assertFalse(Gate::forUser($medico)->allows('ver-finanzas'));
    }

    public function test_administrativo_gestiona_pero_no_es_admin_ni_aprueba(): void
    {
        $administrativo = $this->userWithRole(UserRole::ADMINISTRATIVO);

        $this->assertTrue(Gate::forUser($administrativo)->allows('gestionar-catalogos'));
        $this->assertTrue(Gate::forUser($administrativo)->allows('ver-finanzas'));
        $this->assertTrue(Gate::forUser($administrativo)->allows('cobrar'));

        // Administrativo NO es admin total ni aprueba estudios clínicos.
        $this->assertFalse(Gate::forUser($administrativo)->allows('es-admin'));
        $this->assertFalse(Gate::forUser($administrativo)->allows('ver-todas-sucursales'));
        $this->assertFalse(Gate::forUser($administrativo)->allows('aprobar-interpretacion'));
    }

    public function test_dependencia_solo_lee_interpretaciones(): void
    {
        $dependencia = $this->userWithRole(UserRole::DEPENDENCIA);

        $this->assertTrue(Gate::forUser($dependencia)->allows('ver-interpretaciones'));

        $this->assertFalse(Gate::forUser($dependencia)->allows('cobrar'));
        $this->assertFalse(Gate::forUser($dependencia)->allows('ver-finanzas'));
        $this->assertFalse(Gate::forUser($dependencia)->allows('ver-worklist'));
        $this->assertFalse(Gate::forUser($dependencia)->allows('escribir-interpretacion'));
    }

    public function test_tecnico_hace_mostrador_y_apoyo_ia_pero_no_finanzas_ni_aprueba(): void
    {
        $tecnico = $this->userWithRole(UserRole::TECNICO);

        // Matriz vigente del sistema: el técnico es rol de sala (gestiona la lista de trabajo, recibe y
        // prepara pacientes) + gestiona inventario (medios de contraste que prepara) + ve interpretaciones
        // y usa apoyo IA. NO cobra ni ve caja, como en el sistema anterior (paridad 2026-10-24).
        $this->assertFalse(Gate::forUser($tecnico)->allows('cobrar'));
        $this->assertFalse(Gate::forUser($tecnico)->allows('ver-corte'));
        $this->assertFalse(Gate::forUser($tecnico)->allows('facturar'));
        $this->assertTrue(Gate::forUser($tecnico)->allows('ver-worklist'));
        $this->assertTrue(Gate::forUser($tecnico)->allows('gestionar-inventario'));
        $this->assertTrue(Gate::forUser($tecnico)->allows('ver-interpretaciones'));
        $this->assertTrue(Gate::forUser($tecnico)->allows('apoyo-radiologia'));

        // Pero NO ve finanzas, NO aprueba estudios clínicos ni gestiona catálogos administrativos.
        $this->assertFalse(Gate::forUser($tecnico)->allows('ver-finanzas'));
        $this->assertFalse(Gate::forUser($tecnico)->allows('aprobar-interpretacion'));
        $this->assertFalse(Gate::forUser($tecnico)->allows('gestionar-catalogos'));
    }
}

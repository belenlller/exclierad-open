<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\User;
use App\Models\UserPinnedPatient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ownership del pin de pacientes (M-006). El pin es POR-USUARIO: un usuario no puede
 * ver/editar/desfijar el seguimiento de otro (cierra el IDOR sobre el pin ajeno).
 * Blinda UserPinnedPatientPolicy + el Gate `fijar-pacientes` + el unique de la tabla.
 */
class PinnedPatientOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(UserRole $role = UserRole::MEDICO): User
    {
        $branch = Branch::firstOrCreate(['name' => 'Matriz']);

        return User::create([
            'name' => 'Usuario '.$role->name.'-'.uniqid(),
            'email' => strtolower($role->name).'-'.uniqid().'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role->value,
            'branch_id' => $branch->id,
        ]);
    }

    private function makePatient(string $name = 'Perla'): Patient
    {
        return Patient::create([
            'first_name' => $name,
            'paternal_last_name' => 'Fernandez',
            'birth_date' => '1990-01-01',
            'municipality' => 'Chihuahua',
            'phone_primary' => '6140000000',
        ]);
    }

    public function test_un_usuario_no_puede_desfijar_el_pin_de_otro(): void
    {
        $owner = $this->makeUser();
        $intruso = $this->makeUser();
        $patient = $this->makePatient();

        $pin = UserPinnedPatient::create([
            'user_id' => $owner->id,
            'patient_id' => $patient->id,
            'level' => 'critico',
        ]);

        // El intruso intenta borrar el pin ajeno por id enumerable → 403, el pin sobrevive.
        $this->actingAs($intruso)
            ->deleteJson(route('pinned-patients.destroy', $pin))
            ->assertForbidden();

        $this->assertDatabaseHas('user_pinned_patients', ['id' => $pin->id]);
    }

    public function test_un_usuario_no_puede_reetiquetar_el_pin_de_otro(): void
    {
        $owner = $this->makeUser();
        $intruso = $this->makeUser();
        $patient = $this->makePatient();

        $pin = UserPinnedPatient::create([
            'user_id' => $owner->id,
            'patient_id' => $patient->id,
            'level' => 'observacion',
        ]);

        $this->actingAs($intruso)
            ->patchJson(route('pinned-patients.update', $pin), ['level' => 'critico'])
            ->assertForbidden();

        $this->assertSame('observacion', $pin->fresh()->level);
    }

    public function test_el_dueno_si_puede_desfijar_su_propio_pin(): void
    {
        $owner = $this->makeUser();
        $patient = $this->makePatient();

        $pin = UserPinnedPatient::create([
            'user_id' => $owner->id,
            'patient_id' => $patient->id,
        ]);

        $this->actingAs($owner)
            ->deleteJson(route('pinned-patients.destroy', $pin))
            ->assertOk();

        $this->assertDatabaseMissing('user_pinned_patients', ['id' => $pin->id]);
    }

    public function test_fijar_es_idempotente_no_duplica(): void
    {
        $user = $this->makeUser();
        $patient = $this->makePatient();

        $this->actingAs($user)->postJson(route('pinned-patients.store', $patient))->assertCreated();
        // Segundo intento sobre el mismo paciente: no crea duplicado (unique user_id+patient_id).
        $this->actingAs($user)->postJson(route('pinned-patients.store', $patient))->assertOk();

        $this->assertSame(1, UserPinnedPatient::where('user_id', $user->id)->where('patient_id', $patient->id)->count());
    }

    public function test_el_indice_solo_devuelve_los_pines_propios_con_color_server_side(): void
    {
        $owner = $this->makeUser();
        $otro = $this->makeUser();
        $pA = $this->makePatient('Ana');
        $pB = $this->makePatient('Beto');

        UserPinnedPatient::create(['user_id' => $owner->id, 'patient_id' => $pA->id, 'level' => 'critico']);
        UserPinnedPatient::create(['user_id' => $otro->id, 'patient_id' => $pB->id, 'level' => 'observacion']);

        $res = $this->actingAs($owner)->getJson(route('pinned-patients.index'))->assertOk();

        $res->assertJsonPath('count', 1);
        $res->assertJsonPath('patients.0.patient_id', $pA->id);
        // El color del nivel se resuelve en el backend (crítico → rose).
        $res->assertJsonPath('patients.0.color', 'text-rose-600');
    }

    public function test_la_dependencia_no_puede_fijar_pacientes(): void
    {
        $dependencia = $this->makeUser(UserRole::DEPENDENCIA);
        $patient = $this->makePatient();

        // El rol DEPENDENCIA no tiene el gate `fijar-pacientes` → 403 en la ruta.
        $this->actingAs($dependencia)
            ->postJson(route('pinned-patients.store', $patient))
            ->assertForbidden();
    }
}

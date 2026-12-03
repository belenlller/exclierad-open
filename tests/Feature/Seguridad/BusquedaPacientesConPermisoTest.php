<?php

namespace Tests\Feature\Seguridad;

use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Revisión de seguridad del 23-nov, hallazgo 5: GET /patients/autocomplete no pedía permiso y devolvía correo,
 * domicilio, teléfonos, ocupación y estado civil a cualquier puesto interno. La usan solo las pantallas que agendan
 * o registran (Agenda y su alta por lotes, Lista de trabajo, Hemodiálisis y AgendaQX), y de cada paciente leen
 * nombre, edad, nacimiento, número de estudios, teléfono y domicilio. Ahora pide el permiso de esas pantallas y
 * devuelve solo eso; el filtro de Procedimientos (/interpretations/patients/search) devuelve además sin teléfono ni
 * domicilio. Los pacientes siguen siendo de todas las unidades (D-16). Datos ficticios.
 */
class BusquedaPacientesConPermisoTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    /** Lo que ninguna pantalla lee de la búsqueda. */
    private const NO_SE_USA = ['email', 'phone_secondary', 'state', 'municipality', 'civil_status', 'occupation'];

    protected function setUp(): void
    {
        parent::setUp();
        Setting::flushCache();
        Patient::create([
            'first_name' => 'Ximena', 'paternal_last_name' => 'Buscable', 'maternal_last_name' => 'Ficticia',
            'gender' => 'F', 'birth_date' => '1984-02-03', 'municipality' => 'Municipio Ficticio', 'state' => 'Estado Ficticio',
            'phone_primary' => '5500000001', 'phone_secondary' => '5500000002', 'email' => 'ximena@ficticio.test',
            'address' => 'Calle Ficticia 1', 'occupation' => 'Ocupación ficticia', 'civil_status' => 'Soltera',
        ]);
    }

    private function search(UserRole $role, string $url = '/patients/autocomplete?q=Ximena Buscable')
    {
        return $this->actingAs($this->staff($role, $this->main))->getJson($url);
    }

    public function test_quien_no_agenda_ni_registra_no_usa_la_busqueda(): void
    {
        foreach ([UserRole::MEDICO, UserRole::DOCTOR_EXTERNO, UserRole::RADIOLOGO_MAESTRO, UserRole::RADIOLOGO_RESIDENTE] as $role) {
            $this->search($role)->assertForbidden();
        }
    }

    public function test_quien_agenda_o_registra_recibe_solo_lo_que_la_pantalla_usa(): void
    {
        foreach ([UserRole::RECEPCION, UserRole::TECNICO, UserRole::CAPTURISTA, UserRole::ADMINISTRATIVO, UserRole::ADMIN] as $role) {
            $row = $this->search($role)->assertOk()->assertJsonCount(1)->json('0');
            foreach (self::NO_SE_USA as $field) {
                $this->assertArrayNotHasKey($field, $row, "{$role->name} recibe {$field}");
            }
            // Lo que leen Agenda (teléfono, nacimiento) y Lista de trabajo (teléfono, domicilio).
            $this->assertSame(['5500000001', 'Calle Ficticia 1', '1984-02-03'], [$row['phone_primary'], $row['address'], $row['birth_date']]);
            $this->assertStringContainsString('Ximena Buscable', $row['label']);
        }
    }

    public function test_con_quirofanos_encendido_el_cirujano_busca_en_agenda_qx(): void
    {
        Setting::set('quirofano_enabled', true);
        Setting::flushCache();

        $this->search(UserRole::MEDICO)->assertOk()->assertJsonCount(1);
    }

    public function test_el_filtro_de_procedimientos_no_trae_contacto(): void
    {
        $row = $this->search(UserRole::MEDICO, '/interpretations/patients/search?q=Ximena Buscable')->assertOk()->json('0');

        foreach ([...self::NO_SE_USA, 'phone_primary', 'address'] as $field) {
            $this->assertArrayNotHasKey($field, $row, "Procedimientos recibe {$field}");
        }
        // Lo que lee el filtro: nombre, edad, sexo y número de estudios.
        $this->assertSame(['Ximena Buscable Ficticia', 'F'], [$row['full_name'], $row['gender']]);
        $this->assertArrayHasKey('age', $row);
        $this->assertArrayHasKey('studies_count', $row);
    }
}

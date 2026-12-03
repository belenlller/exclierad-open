<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\PatientUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\TestCase;

/**
 * Ligar un expediente a una cuenta del portal como representante o tutor (revisión del 28-nov-2026).
 *
 * `POST /portal-links` solo pedía `can:ver-pacientes`: cualquier persona del personal con esa vista
 * (Recepción, Técnico, Capturista…) ligaba el expediente de cualquier paciente a cualquier cuenta del
 * portal, incluida la suya, por id. Ninguna pantalla lo usa: queda cerrado a Administración.
 */
class VinculoRepresentantePortalTest extends TestCase
{
    use BuildsPortalFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalFixtures();
    }

    private function datos(): array
    {
        $paciente = $this->patient(['first_name' => 'Menor', 'birth_date' => '2015-05-05']);
        $this->study($paciente); // con un estudio en la unidad (H7: sin estudios en la unidad de quien liga, se rechaza)
        $cuenta = PatientUser::create(['name' => 'Cuenta Ficticia']);

        return ['patient_user_id' => $cuenta->id, 'patient_id' => $paciente->id, 'relationship' => 'tutor'];
    }

    public function test_el_personal_que_no_es_administracion_no_liga_expedientes_a_cuentas(): void
    {
        $datos = $this->datos();

        foreach ([UserRole::RECEPCION, UserRole::TECNICO, UserRole::ADMINISTRATIVO] as $rol) {
            $this->actingAs($this->staff($rol))->post('/portal-links', $datos)->assertForbidden();
        }

        $this->assertDatabaseMissing('patient_user_links', ['patient_id' => $datos['patient_id']]);
        $this->assertFalse(AuditLog::where('action', 'PATIENT_REPRESENTATIVE_LINKED')->exists());
    }

    public function test_administracion_si_liga_y_queda_en_la_bitacora(): void
    {
        $datos = $this->datos();
        $admin = $this->staff(UserRole::ADMIN);

        $this->actingAs($admin)->post('/portal-links', $datos)->assertRedirect();

        $this->assertDatabaseHas('patient_user_links', [
            'patient_user_id' => $datos['patient_user_id'], 'patient_id' => $datos['patient_id'],
            'relationship' => 'tutor', 'created_by_user_id' => $admin->id,
        ]);
        $this->assertTrue(AuditLog::where('action', 'PATIENT_REPRESENTATIVE_LINKED')
            ->where('user_id', $admin->id)->where('patient_id', $datos['patient_id'])->exists());
    }
}

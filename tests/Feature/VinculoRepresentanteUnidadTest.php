<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\PatientUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\TestCase;

/**
 * La liga de representante revisa la unidad (revisión independiente del 29-nov-2026, H7). Exigía
 * Administración pero no la unidad. Los pacientes no tienen unidad propia: cuenta la de sus estudios. Si
 * el paciente no tiene estudios en la unidad de quien liga (o en ninguna, si ve todas), se rechaza.
 */
class VinculoRepresentanteUnidadTest extends TestCase
{
    use BuildsPortalFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalFixtures();
    }

    private function ligar($paciente)
    {
        return $this->actingAs($this->staff(UserRole::ADMIN), 'web')->post('/portal-links', [
            'patient_user_id' => PatientUser::create(['name' => 'Cuenta Ficticia'])->id,
            'patient_id' => $paciente->id, 'relationship' => 'tutor',
        ]);
    }

    public function test_un_paciente_sin_estudios_en_la_unidad_de_quien_liga_se_rechaza(): void
    {
        $this->ligar($this->patient(['first_name' => 'Menor', 'birth_date' => '2015-05-05']))->assertForbidden();
        $this->assertDatabaseCount('patient_user_links', 0);
    }

    public function test_con_estudios_en_su_unidad_si_liga(): void
    {
        $paciente = $this->patient(['first_name' => 'Menor', 'birth_date' => '2015-05-05']);
        $this->study($paciente);

        $this->ligar($paciente)->assertRedirect();
        $this->assertDatabaseCount('patient_user_links', 1);
    }
}

<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\PatientUser;
use App\Models\PatientUserLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\TestCase;

/**
 * `POST /patients/{id}/transition-adult` revoca las ligas de tutor de un expediente (revisión
 * independiente del 29-nov-2026). Solo pedía `ver-pacientes`: cualquiera del personal con esa vista le
 * quitaba al tutor el acceso al expediente de un menor. Ninguna pantalla lo usa: queda en Administración.
 */
class TransicionMayoriaDeEdadTest extends TestCase
{
    use BuildsPortalFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalFixtures();
    }

    public function test_solo_administracion_revoca_las_ligas_de_tutor(): void
    {
        $menor = $this->patient(['first_name' => 'Menor', 'birth_date' => '2008-05-05']);
        $liga = PatientUserLink::create([
            'patient_user_id' => PatientUser::create(['name' => 'Tutor Ficticio'])->id, 'patient_id' => $menor->id,
            'relationship' => 'tutor', 'consent_at' => now(),
        ]);

        foreach ([UserRole::RECEPCION, UserRole::TECNICO, UserRole::ADMINISTRATIVO] as $rol) {
            $this->actingAs($this->staff($rol), 'web')->post("/patients/{$menor->id}/transition-adult")->assertForbidden();
        }
        $this->assertNull($liga->fresh()->revoked_at);

        $this->actingAs($this->staff(UserRole::ADMIN), 'web')->post("/patients/{$menor->id}/transition-adult")->assertRedirect();
        $this->assertNotNull($liga->fresh()->revoked_at);
    }
}

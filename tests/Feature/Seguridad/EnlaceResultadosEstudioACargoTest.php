<?php

namespace Tests\Feature\Seguridad;

use App\Enums\UserRole;
use App\Models\ResultToken;
use App\Models\Setting;
use App\Models\Study;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Revisión de seguridad del 23-nov, hallazgo 2: el enlace del portal que se comparte por WhatsApp desde
 * Procedimientos (POST /studies/{id}/token) se emitía con StudyPolicy::viewResults, que suma el acceso temporal
 * y deja a los radiólogos cualquier sede: un técnico con un acceso de solo ver, o un médico sobre un estudio que
 * su bandeja no le enseña, mandaba el resultado al paciente. Ahora pide el permiso de la pantalla de donde sale
 * el botón (consultar-interpretaciones, como «Enviar por correo») y el estudio a cargo (StudyAccess::canAttend).
 * Datos ficticios.
 */
class EnlaceResultadosEstudioACargoTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::flushCache();
    }

    private function token(Study $study, \App\Models\User $user)
    {
        return $this->actingAs($user)->postJson(route('studies.token', $study->id));
    }

    public function test_con_acceso_temporal_no_se_emite_el_enlace_del_portal(): void
    {
        $study = $this->studyIn($this->main);
        $tecnico = $this->staff(UserRole::TECNICO, $this->other);
        $this->actingAs($this->staff(UserRole::MEDICO, null))
            ->postJson("/estudios/{$study->id}/accesos", ['user_id' => $tecnico->id, 'hours' => 2, 'reason' => 'Segunda opinión'])
            ->assertCreated();
        $tecnico = $tecnico->fresh();
        $this->assertTrue($tecnico->can('viewResults', $study));

        $this->token($study, $tecnico)->assertForbidden();
        $this->assertSame(0, ResultToken::where('study_id', $study->id)->count());
    }

    public function test_un_estudio_que_su_bandeja_no_le_ensena_tampoco(): void
    {
        $study = $this->studyIn($this->main);
        // Radiólogo casado a otra unidad, sin «Ver todas las unidades»: StudyPolicy::view lo deja ver, pero su
        // bandeja de Procedimientos no le enseña este estudio.
        $medico = $this->staff(UserRole::MEDICO, $this->other);
        $this->assertTrue($medico->can('viewResults', $study));

        $this->token($study, $medico)->assertForbidden();
        $this->assertSame(0, ResultToken::where('study_id', $study->id)->count());
    }

    public function test_quien_atiende_el_estudio_lo_sigue_emitiendo(): void
    {
        $study = $this->studyIn($this->main);

        foreach ([UserRole::MEDICO, UserRole::RECEPCION, UserRole::TECNICO, UserRole::ADMIN] as $role) {
            $this->token($study, $this->staff($role, $this->main))->assertOk()->assertJsonStructure(['url', 'expires_at']);
        }
        $this->assertSame('whatsapp', ResultToken::where('study_id', $study->id)->latest('id')->first()->channel);
    }
}

<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\Setting;
use App\Models\StudyAccessGrant;
use App\Models\StudyPresence;
use App\Models\User;
use App\Support\ImagingScope;
use App\Support\ReferrerImaging;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Matriz 2, renglones 12 y 15: aviso de estudio abierto por otra persona sin bloquear, y acceso temporal a un
 * estudio para otra cuenta con vencimiento, revocación y bitácora. Incluye quién puede y quién no.
 */
class Matriz2PresenciaYAccesoTemporalTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    // ── Renglón 12 ─────────────────────────────────────────────────────────

    public function test_avisa_quien_tiene_abierto_el_estudio_sin_bloquear(): void
    {
        $study = $this->studyIn($this->main);
        $a = $this->staff(UserRole::MEDICO, null);
        $b = $this->staff(UserRole::MEDICO, null);

        $this->actingAs($a)->postJson("/estudios/{$study->id}/presencia", ['context' => 'interpretacion'])
            ->assertOk()->assertJson(['others' => []]);
        $res = $this->actingAs($b)->postJson("/estudios/{$study->id}/presencia", ['context' => 'interpretacion'])->assertOk();
        $this->assertSame($a->id, $res->json('others.0.user_id'));
        $this->assertSame('interpretación', $res->json('others.0.context'));
        $this->assertTrue(AuditLog::where('user_id', $b->id)->where('study_id', $study->id)->where('action', 'STUDY_CONCURRENT_OPEN')->exists());
        // Un latido más no repite la bitácora.
        $this->actingAs($b)->postJson("/estudios/{$study->id}/presencia", ['context' => 'interpretacion'])->assertOk();
        $this->assertSame(1, AuditLog::where('user_id', $b->id)->where('action', 'STUDY_CONCURRENT_OPEN')->count());
        // A también ve a B.
        $this->assertSame($b->id, $this->actingAs($a)->postJson("/estudios/{$study->id}/presencia", ['context' => 'interpretacion'])->json('others.0.user_id'));

        // Sin latido en 90 s ya no cuenta; al salir se borra su presencia.
        $this->travel(2)->minutes();
        $this->actingAs($b)->postJson("/estudios/{$study->id}/presencia", ['context' => 'sala'])->assertOk()->assertJson(['others' => []]);
        $this->actingAs($b)->deleteJson("/estudios/{$study->id}/presencia?context=sala")->assertOk();
        $this->assertFalse(StudyPresence::where('user_id', $b->id)->where('context', 'sala')->exists());
    }

    public function test_presencia_respeta_quien_ve_el_estudio(): void
    {
        $study = $this->studyIn($this->main);
        $ajeno = $this->staff(UserRole::RECEPCION, $this->other);
        $this->actingAs($ajeno)->postJson("/estudios/{$study->id}/presencia", ['context' => 'sala'])->assertForbidden();
        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main))
            ->postJson("/estudios/{$study->id}/presencia", ['context' => 'otro'])->assertStatus(422);
    }

    // ── Renglón 15 ─────────────────────────────────────────────────────────

    public function test_acceso_temporal_se_concede_vence_y_se_revoca_en_el_servidor(): void
    {
        $study = $this->studyIn($this->main);
        $study->update(['pacs_study_uid' => '1.2.826.0.1.3680043.8.498.11']);
        $medico = $this->staff(UserRole::MEDICO, null);
        $tecnico = $this->staff(UserRole::TECNICO, $this->other);

        // Sin acceso: otra sede, ni el estudio ni sus imágenes.
        $this->assertFalse($tecnico->can('view', $study));
        $this->assertFalse(ImagingScope::allowsStudy($tecnico, $study));
        $this->assertFalse(ImagingScope::allowsUid($tecnico, $study->pacs_study_uid));
        $this->actingAs($tecnico)->getJson("/imagenes/estudios/{$study->id}")->assertNotFound();

        $grant = $this->actingAs($medico)->postJson("/estudios/{$study->id}/accesos", [
            'user_id' => $tecnico->id, 'hours' => 2, 'reason' => 'Revisión de técnica',
        ])->assertCreated()->json('grant');
        $this->assertTrue($grant['active']);
        $this->assertTrue(AuditLog::where('action', 'STUDY_ACCESS_GRANTED')->where('study_id', $study->id)->where('user_id', $medico->id)->exists());

        $tecnico = $tecnico->fresh();
        $this->assertTrue($tecnico->can('view', $study));
        $this->assertTrue(ImagingScope::allowsStudy($tecnico, $study));
        $this->assertTrue(ImagingScope::allowsUid($tecnico, $study->pacs_study_uid));
        $this->actingAs($tecnico)->getJson("/imagenes/estudios/{$study->id}")->assertOk();
        // Solo ver: el acceso no abre otros estudios de esa sede.
        $otro = $this->studyIn($this->main);
        $this->assertFalse($tecnico->can('view', $otro));

        // «Compartidos conmigo» lo lista para él y no para otros.
        $this->actingAs($tecnico)->get('/estudios-compartidos')->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('Matriz2/EstudiosCompartidos')->has('grants', 1)->where('grants.0.study_id', $study->id));
        $this->actingAs($this->staff(UserRole::TECNICO, $this->other))->get('/estudios-compartidos')->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->has('grants', 0));

        // Revocado: deja de valer en la siguiente petición.
        $this->actingAs($medico)->postJson("/estudios/{$study->id}/accesos/{$grant['id']}/revocar")->assertOk()->assertJsonPath('grant.active', false);
        $this->assertTrue(AuditLog::where('action', 'STUDY_ACCESS_REVOKED')->where('study_id', $study->id)->exists());
        $this->assertFalse($tecnico->can('view', $study));
        $this->assertFalse(ImagingScope::allowsStudy($tecnico, $study));
        $this->actingAs($tecnico)->getJson("/imagenes/estudios/{$study->id}")->assertNotFound();

        // Vencido: igual que sin acceso.
        $this->actingAs($medico)->postJson("/estudios/{$study->id}/accesos", ['user_id' => $tecnico->id, 'hours' => 1])->assertCreated();
        $this->assertTrue(ImagingScope::allowsStudy($tecnico, $study));
        $this->travel(61)->minutes();
        $this->assertFalse(ImagingScope::allowsStudy($tecnico, $study));
        $this->assertFalse($tecnico->can('view', $study));
    }

    public function test_quien_puede_conceder_y_a_quien(): void
    {
        $study = $this->studyIn($this->main);
        $tecnico = $this->staff(UserRole::TECNICO, $this->other);
        $payload = ['user_id' => $tecnico->id, 'hours' => 4];

        foreach ([UserRole::RECEPCION, UserRole::TECNICO, UserRole::RADIOLOGO_RESIDENTE, UserRole::CAPTURISTA] as $role) {
            $this->actingAs($this->staff($role, $this->main))->postJson("/estudios/{$study->id}/accesos", $payload)->assertForbidden();
            $this->actingAs($this->staff($role, $this->main))->getJson("/estudios/{$study->id}/accesos")->assertForbidden();
        }
        $this->assertSame(0, StudyAccessGrant::count());

        $admin = $this->staff(UserRole::ADMIN, null);
        $this->actingAs($admin)->postJson("/estudios/{$study->id}/accesos", ['user_id' => $admin->id, 'hours' => 4])->assertStatus(422);
        $dep = $this->staff(UserRole::DEPENDENCIA, $this->main);
        $this->actingAs($admin)->postJson("/estudios/{$study->id}/accesos", ['user_id' => $dep->id, 'hours' => 4])->assertStatus(422);
        $this->actingAs($admin)->postJson("/estudios/{$study->id}/accesos", ['user_id' => $tecnico->id, 'hours' => 721])->assertStatus(422);
        $this->actingAs($admin)->postJson("/estudios/{$study->id}/accesos", $payload)->assertCreated();
        $maestro = $this->staff(UserRole::RADIOLOGO_MAESTRO, null);
        $this->actingAs($maestro)->getJson("/estudios/{$study->id}/accesos")->assertOk()->assertJsonCount(1, 'grants');

        // Revocar con la ruta de otro estudio no funciona.
        $grantId = StudyAccessGrant::first()->id;
        $otro = $this->studyIn($this->main);
        $this->actingAs($admin)->postJson("/estudios/{$otro->id}/accesos/{$grantId}/revocar")->assertNotFound();
        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main))->postJson("/estudios/{$study->id}/accesos/{$grantId}/revocar")->assertForbidden();
        $this->assertNull(StudyAccessGrant::first()->revoked_at);
    }

    public function test_medico_referente_con_acceso_temporal_a_un_estudio_que_no_envio(): void
    {
        Setting::set(ReferrerImaging::SETTING, true);
        $doctor = Doctor::create(['name' => 'Dra. Referente Ficticia']);
        $referente = $this->staff(UserRole::DOCTOR, null);
        $referente->forceFill(['doctor_id' => $doctor->id])->save();
        $study = $this->studyIn($this->main);
        $study->update(['pacs_study_uid' => '1.2.826.0.1.3680043.8.498.22']);

        $this->assertFalse(ReferrerImaging::allowsStudy($referente->fresh(), $study));
        $this->assertFalse($referente->fresh()->can('view', $study));
        StudyAccessGrant::create(['study_id' => $study->id, 'user_id' => $referente->id, 'granted_by' => $this->staff(UserRole::ADMIN, null)->id, 'expires_at' => now()->addHour()]);
        $this->assertTrue(ReferrerImaging::allowsStudy($referente->fresh(), $study));
        $this->assertTrue(ReferrerImaging::allowsUid($referente->fresh(), $study->pacs_study_uid));
        $this->assertTrue($referente->fresh()->can('view', $study));
    }
}

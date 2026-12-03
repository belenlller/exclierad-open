<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\PatientLoginCode;
use App\Models\PatientUser;
use App\Models\PatientUserChannel;
use App\Models\PatientUserLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\Feature\Concerns\OpensResultPortal;
use Tests\TestCase;

/**
 * Una liga existente no se degrada ni se reactiva desde el portal, y el expediente de un menor no se
 * liga como propio (revisión independiente del 29-nov-2026, H1).
 *
 * `linkPatient` usaba `updateOrCreate` con 'self': un tutor que abría el enlace del menor y reclamaba
 * con su propio correo convertía su liga de tutor en 'self' (perdía quién la creó y la transición a la
 * mayoría de edad ya no la revocaba), reactivaba ligas revocadas y, con un correo nuevo, creaba una
 * cuenta «propia» del menor.
 */
class PortalLigaNoSeDegradaTest extends TestCase
{
    use BuildsPortalFixtures;
    use OpensResultPortal;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalFixtures();
    }

    private function menor(): Patient
    {
        return $this->patient(['first_name' => 'Menor', 'birth_date' => now()->subYears(10)->toDateString()]);
    }

    private function admin(): User
    {
        return $this->staff(UserRole::ADMIN);
    }

    /** Cuenta del tutor con su correo verificado y la liga de tutor que creó el personal. */
    private function tutorDe(Patient $menor, User $porQuien, bool $revocada = false): PatientUser
    {
        $tutor = PatientUser::create(['name' => 'Tutor Ficticio']);
        PatientUserChannel::create([
            'patient_user_id' => $tutor->id, 'type' => 'email', 'value' => 'tutor@ejemplo.test',
            'verified_at' => now(), 'is_primary' => true,
        ]);
        PatientUserLink::create([
            'patient_user_id' => $tutor->id, 'patient_id' => $menor->id, 'relationship' => 'tutor',
            'consent_at' => now(), 'created_by_user_id' => $porQuien->id, 'revoked_at' => $revocada ? now() : null,
        ]);

        return $tutor;
    }

    /** El tutor abre el enlace del menor (token + fecha), «Crear mi cuenta» con un correo y pone el código. */
    private function reclamarDesdeElEnlace(Patient $menor, string $correo): void
    {
        $this->withSession($this->portalSessionFor($this->study($menor)))
            ->post('/portal/crear-cuenta', ['email' => $correo])
            ->assertRedirect(route('portal.login'));
        PatientLoginCode::where('channel_value', $correo)->latest('id')->firstOrFail()
            ->update(['code_hash' => Hash::make('123456')]);
        $this->post('/portal/login/verify', ['email' => $correo, 'code' => '123456']);
    }

    public function test_el_tutor_que_reclama_con_su_correo_no_vuelve_self_su_liga_y_la_mayoria_de_edad_la_revoca(): void
    {
        $menor = $this->menor();
        $admin = $this->admin();
        $tutor = $this->tutorDe($menor, $admin);

        $this->reclamarDesdeElEnlace($menor, 'tutor@ejemplo.test');
        $this->assertAuthenticatedAs($tutor, 'patient');

        $liga = PatientUserLink::where('patient_user_id', $tutor->id)->where('patient_id', $menor->id)->sole();
        $this->assertSame('tutor', $liga->relationship, 'La liga de tutor no se vuelve «self».');
        $this->assertSame($admin->id, (int) $liga->created_by_user_id, 'No se pierde quién creó la liga.');

        // La transición a la mayoría de edad la sigue revocando.
        $this->post('/portal/logout');
        $this->actingAs($admin, "web")->post("/patients/{$menor->id}/transition-adult")->assertRedirect();
        $this->assertNotNull($liga->fresh()->revoked_at);
    }

    public function test_una_liga_revocada_no_se_reactiva_desde_el_portal(): void
    {
        $menor = $this->menor();
        $tutor = $this->tutorDe($menor, $this->admin(), revocada: true);

        $this->reclamarDesdeElEnlace($menor, 'tutor@ejemplo.test');

        $this->assertNotNull(PatientUserLink::where('patient_user_id', $tutor->id)->sole()->revoked_at,
            'Solo el personal reactiva una liga revocada.');
        $this->assertSame([], $tutor->fresh()->accessiblePatientIds());
    }

    public function test_con_un_correo_nuevo_el_expediente_del_menor_se_liga_como_tutor(): void
    {
        $menor = $this->menor();

        $this->reclamarDesdeElEnlace($menor, 'nuevo.tutor@ejemplo.test');

        $cuenta = PatientUser::findOrFail(PatientUserChannel::where('value', 'nuevo.tutor@ejemplo.test')->sole()->patient_user_id);
        $this->assertAuthenticatedAs($cuenta, 'patient');
        $this->assertSame('tutor', PatientUserLink::where('patient_user_id', $cuenta->id)->sole()->relationship);
        $this->assertSame('tutor', AuditLog::where('action', 'PATIENT_ACCOUNT_CREATED')->sole()->new_values['relationship'] ?? null);
    }
}

<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\PatientLoginCode;
use App\Models\PatientUser;
use App\Models\PatientUserChannel;
use App\Models\PatientUserLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\Feature\Concerns\OpensResultPortal;
use Tests\TestCase;

/**
 * Cuentas que se crearon antes con el correo dado por verificado sin probarlo (revisión independiente
 * del 29-nov-2026, H2). Si alguien plantó una con el correo de C y su contraseña, cuando C crea su
 * cuenta y pone el código su expediente cae en esa cuenta y el otro entraba con su contraseña.
 *
 * Ahora la PRIMERA vez que el dueño comprueba ese correo con un código se anula la contraseña anterior
 * de la cuenta y se cierran sus demás sesiones; ningún expediente se liga por contraseña.
 */
class PortalPrimeraPruebaDelCorreoTest extends TestCase
{
    use BuildsPortalFixtures;
    use OpensResultPortal;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalFixtures();
    }

    private const CORREO_C = 'paciente.c@ejemplo.test';

    private function paciente(string $nombre, string $nacimiento): Patient
    {
        return $this->patient(['first_name' => $nombre, 'birth_date' => $nacimiento]);
    }

    /** Como las dejaba producción antes: correo marcado verificado al crearla, sin ningún código usado. */
    private function cuentaPlantada(Patient $delAtacante): PatientUser
    {
        $x = PatientUser::create(['name' => 'Plantada', 'password' => 'clave-del-atacante']);
        PatientUserChannel::create([
            'patient_user_id' => $x->id, 'type' => 'email', 'value' => self::CORREO_C,
            'verified_at' => now(), 'is_primary' => true,
        ]);
        PatientUserLink::create([
            'patient_user_id' => $x->id, 'patient_id' => $delAtacante->id, 'relationship' => 'self', 'consent_at' => now(),
        ]);

        return $x;
    }

    public function test_la_primera_prueba_del_correo_anula_la_contrasena_y_cierra_las_otras_sesiones(): void
    {
        $atacante = $this->paciente('Alberto', '1990-02-02');
        $c = $this->paciente('Carla', '1970-01-01');
        $x = $this->cuentaPlantada($atacante);

        // El atacante entra con su contraseña en su navegador, minutos antes.
        $this->travelTo(now()->subMinutes(10));
        $this->post('/portal/login/password', ['email' => self::CORREO_C, 'password' => 'clave-del-atacante']);
        $this->assertAuthenticatedAs($x, 'patient');
        $sesionDelAtacante = [
            Auth::guard('patient')->getName() => $x->id,
            'portal_sesion_desde' => now()->getTimestamp(),
            'patient_auth_id' => $atacante->id,
        ];
        $this->travelBack();

        // C, en su navegador, reclama su expediente con su correo y pone el código.
        $this->flushSession();
        Auth::forgetGuards();
        $this->withSession($this->portalSessionFor($this->study($c)))
            ->post('/portal/crear-cuenta', ['email' => self::CORREO_C]);
        PatientLoginCode::where('channel_value', self::CORREO_C)->latest('id')->firstOrFail()
            ->update(['code_hash' => Hash::make('123456')]);
        $this->post('/portal/login/verify', ['email' => self::CORREO_C, 'code' => '123456']);
        $this->assertAuthenticatedAs($x, 'patient');
        $this->assertContains($c->id, $x->fresh()->accessiblePatientIds());

        // La contraseña que puso el atacante ya no existe.
        $this->assertFalse($x->fresh()->hasPassword());
        $this->assertTrue(AuditLog::where('action', 'PATIENT_ACCOUNT_FIRST_PROOF')->where('model_id', $x->id)->exists());

        // La sesión que el atacante abrió antes queda cerrada en su siguiente petición.
        $this->flushSession();
        Auth::forgetGuards();
        $this->withSession($sesionDelAtacante)->get('/portal')->assertRedirect();
        $this->assertGuest('patient');
        $this->assertNull(session('patient_auth_id'));

        // Y con la contraseña ya no entra.
        Auth::forgetGuards();
        $this->post('/portal/login/password', ['email' => self::CORREO_C, 'password' => 'clave-del-atacante']);
        $this->assertGuest('patient');
    }

    public function test_entrar_con_contrasena_no_aplica_una_liga_pendiente(): void
    {
        $atacante = $this->paciente('Alberto', '1990-02-02');
        $otro = $this->paciente('Otro', '1980-03-03');
        $x = $this->cuentaPlantada($atacante);

        // En el navegador queda una liga pendiente hacia el correo de X; se entra por contraseña, no por código.
        $this->withSession($this->portalSessionFor($this->study($otro)))
            ->post('/portal/crear-cuenta', ['email' => self::CORREO_C]);
        $this->post('/portal/login/password', ['email' => self::CORREO_C, 'password' => 'clave-del-atacante']);

        $this->assertNotContains($otro->id, $x->fresh()->accessiblePatientIds());
        $this->assertNull(session('portal_vinculo_pendiente'));
    }

    public function test_quien_ya_habia_probado_su_correo_conserva_su_contrasena(): void
    {
        $p = $this->paciente('Paula', '1985-05-05');
        $cuenta = $this->cuentaPlantada($p); // misma forma, pero ya hubo un código usado para ese correo
        PatientLoginCode::create([
            'channel_type' => 'email', 'channel_value' => self::CORREO_C, 'code_hash' => Hash::make('000000'),
            'patient_user_id' => $cuenta->id, 'expires_at' => now()->subDay(), 'used_at' => now()->subDay(),
        ]);

        $this->post('/portal/login/code', ['email' => self::CORREO_C]);
        PatientLoginCode::where('channel_value', self::CORREO_C)->whereNull('used_at')->latest('id')->firstOrFail()
            ->update(['code_hash' => Hash::make('654321')]);
        $this->post('/portal/login/verify', ['email' => self::CORREO_C, 'code' => '654321']);

        $this->assertAuthenticatedAs($cuenta, 'patient');
        $this->assertTrue($cuenta->fresh()->hasPassword());
    }
}

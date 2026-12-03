<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\PatientLoginCode;
use App\Models\PatientUser;
use App\Models\PatientUserChannel;
use App\Models\PatientUserLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\Feature\Concerns\OpensResultPortal;
use Tests\TestCase;

/**
 * «Crear mi cuenta» del portal con un correo que ya es de otra cuenta (revisión del 28-nov-2026).
 *
 * Antes: quien superaba enlace y fecha de nacimiento de SU estudio escribía el correo de la cuenta
 * de otro paciente y el sistema le abría sesión como esa cuenta (`loginUsingId`), con su historial e
 * imágenes, y además le colgaba su expediente. Sin registro en la bitácora.
 *
 * Ahora: no se abre sesión ni se liga nada; se manda a ESE correo el código de un solo uso del
 * inicio de sesión y el expediente se liga solo al verificarlo. El intento y la liga quedan en la
 * bitácora, sin el código.
 *
 * Datos ficticios: correos en el dominio reservado `ejemplo.test`.
 */
class PortalReclamoCorreoAjenoTest extends TestCase
{
    use BuildsPortalFixtures;
    use OpensResultPortal;
    use RefreshDatabase;

    private const CORREO_B = 'paciente.b@ejemplo.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalFixtures();
    }

    private function cuentaCon(string $correo, Patient $paciente): PatientUser
    {
        $cuenta = PatientUser::create(['name' => $paciente->first_name]);
        PatientUserChannel::create([
            'patient_user_id' => $cuenta->id, 'type' => 'email', 'value' => $correo,
            'verified_at' => now(), 'is_primary' => true,
        ]);
        PatientUserLink::create([
            'patient_user_id' => $cuenta->id, 'patient_id' => $paciente->id,
            'relationship' => 'self', 'consent_at' => now(),
        ]);

        return $cuenta;
    }

    /** Sesión de enlace ya abierta (token + 2º factor) sobre un estudio del paciente. */
    private function sesionDeEnlace(Patient $paciente): array
    {
        return $this->portalSessionFor($this->study($paciente));
    }

    /** El código real solo se guarda con hash: la prueba fija uno conocido en el último emitido. */
    private function fijarCodigo(string $correo, string $codigo): void
    {
        PatientLoginCode::where('channel_value', $correo)->latest('id')->firstOrFail()
            ->update(['code_hash' => Hash::make($codigo)]);
    }

    public function test_con_el_enlace_de_a_y_el_correo_de_b_no_se_entra_a_b_ni_se_liga_nada(): void
    {
        $b = $this->patient(['first_name' => 'Beatriz', 'email' => self::CORREO_B, 'birth_date' => '1970-01-01']);
        $cuentaB = $this->cuentaCon(self::CORREO_B, $b);
        $a = $this->patient(['first_name' => 'Alberto', 'email' => 'paciente.a@ejemplo.test']);

        $respuesta = $this->withSession($this->sesionDeEnlace($a))
            ->post('/portal/crear-cuenta', ['email' => '  Paciente.B@Ejemplo.test ']);

        $respuesta->assertRedirect(route('portal.login'));
        // A conserva su propia sesión de enlace (H6, 29-nov); lo que no obtiene es la cuenta de B.
        $this->assertGuest('patient');
        $this->assertDatabaseMissing('patient_user_links', ['patient_id' => $a->id]);
        $this->assertSame(1, PatientUserLink::count(), 'No debe nacer ningún vínculo nuevo.');
        $this->assertSame(1, PatientUser::count(), 'No debe nacer otra cuenta con el correo de B.');

        $codigo = PatientLoginCode::where('channel_value', self::CORREO_B)->sole();
        $this->assertSame($cuentaB->id, (int) $codigo->patient_user_id);

        $intento = AuditLog::where('action', 'PATIENT_ACCOUNT_CLAIM_EXISTING')->sole();
        $this->assertSame($a->id, (int) $intento->patient_id);
        $this->assertSame($cuentaB->id, (int) $intento->model_id);
        $this->assertNull($intento->new_values);
        $this->assertFalse(AuditLog::where('action', 'PATIENT_ACCOUNT_LINKED')->exists());

        $this->get('/portal')->assertRedirect();
        $this->assertGuest('patient');
    }

    public function test_sin_el_codigo_de_b_no_se_completa_la_liga_y_la_liga_pendiente_no_se_reutiliza(): void
    {
        $b = $this->patient(['first_name' => 'Beatriz', 'email' => self::CORREO_B, 'birth_date' => '1970-01-01']);
        $cuentaB = $this->cuentaCon(self::CORREO_B, $b);
        $a = $this->patient(['first_name' => 'Alberto', 'email' => 'paciente.a@ejemplo.test']);
        $cuentaA = $this->cuentaCon('paciente.a@ejemplo.test', $a);

        $this->withSession($this->sesionDeEnlace($a))
            ->post('/portal/crear-cuenta', ['email' => self::CORREO_B])
            ->assertRedirect(route('portal.login'));

        $this->fijarCodigo(self::CORREO_B, '111111');
        $this->post('/portal/login/verify', ['email' => self::CORREO_B, 'code' => '222222'])
            ->assertRedirect(route('portal.login'));
        $this->assertGuest('patient');

        $this->post('/portal/login/code', ['email' => 'paciente.a@ejemplo.test']);
        $this->fijarCodigo('paciente.a@ejemplo.test', '333333');
        $this->post('/portal/login/verify', ['email' => 'paciente.a@ejemplo.test', 'code' => '333333']);
        $this->assertAuthenticatedAs($cuentaA, 'patient');
        $this->assertDatabaseMissing('patient_user_links', ['patient_user_id' => $cuentaB->id, 'patient_id' => $a->id]);

        $this->post('/portal/logout');
        $this->post('/portal/login/code', ['email' => self::CORREO_B]);
        $this->fijarCodigo(self::CORREO_B, '444444');
        $this->post('/portal/login/verify', ['email' => self::CORREO_B, 'code' => '444444']);
        $this->assertAuthenticatedAs($cuentaB, 'patient');
        $this->assertDatabaseMissing('patient_user_links', ['patient_user_id' => $cuentaB->id, 'patient_id' => $a->id]);
        $this->assertFalse(AuditLog::where('action', 'PATIENT_ACCOUNT_LINKED')->exists());
    }

    public function test_un_correo_nuevo_sigue_creando_la_cuenta_y_ligando_el_expediente(): void
    {
        $a = $this->patient(['first_name' => 'Alberto', 'email' => 'paciente.a@ejemplo.test']);

        // Desde la segunda vuelta (28-nov) la cuenta nace al verificar el código enviado a ese correo
        // (PortalCorreoNuevoVerificadoTest); la respuesta es la misma que con un correo con cuenta.
        $this->withSession($this->sesionDeEnlace($a))
            ->post('/portal/crear-cuenta', [
                'email' => 'nuevo.a@ejemplo.test',
                'password' => 'clave-de-prueba-1', 'password_confirmation' => 'clave-de-prueba-1',
            ])
            ->assertRedirect(route('portal.login'));
        $this->fijarCodigo('nuevo.a@ejemplo.test', '123456');
        $this->post('/portal/login/verify', ['email' => 'nuevo.a@ejemplo.test', 'code' => '123456'])
            ->assertRedirect(route('portal.home'));

        $cuentaId = (int) PatientUserChannel::where('value', 'nuevo.a@ejemplo.test')->sole()->patient_user_id;
        $this->assertAuthenticatedAs(PatientUser::findOrFail($cuentaId), 'patient');
        $this->assertDatabaseHas('patient_user_links', [
            'patient_user_id' => $cuentaId, 'patient_id' => $a->id, 'relationship' => 'self',
        ]);
        $this->assertTrue(AuditLog::where('action', 'PATIENT_ACCOUNT_CREATED')
            ->where('patient_id', $a->id)->where('model_id', $cuentaId)->exists());
    }

    public function test_ya_tengo_cuenta_liga_el_expediente_al_verificar_el_codigo_y_lo_registra(): void
    {
        $b = $this->patient(['first_name' => 'Beatriz', 'email' => self::CORREO_B]);
        $cuentaB = $this->cuentaCon(self::CORREO_B, $b);
        $duplicado = $this->patient(['first_name' => 'Beatriz', 'email' => self::CORREO_B]);

        $this->withSession($this->sesionDeEnlace($duplicado))
            ->post('/portal/crear-cuenta', ['email' => self::CORREO_B])
            ->assertRedirect(route('portal.login'));
        $this->assertGuest('patient');
        $this->assertDatabaseMissing('patient_user_links', ['patient_id' => $duplicado->id]);

        $this->fijarCodigo(self::CORREO_B, '123456');
        $this->post('/portal/login/verify', ['email' => self::CORREO_B, 'code' => '123456'])
            ->assertRedirect(route('portal.home'));

        $this->assertAuthenticatedAs($cuentaB, 'patient');
        $this->assertDatabaseHas('patient_user_links', [
            'patient_user_id' => $cuentaB->id, 'patient_id' => $duplicado->id, 'relationship' => 'self',
        ]);
        $liga = AuditLog::where('action', 'PATIENT_ACCOUNT_LINKED')->sole();
        $this->assertSame($duplicado->id, (int) $liga->patient_id);
        $this->assertSame($cuentaB->id, (int) $liga->model_id);
        $this->assertSame(1, AuditLog::where('action', 'PATIENT_ACCOUNT_CLAIM_EXISTING')->count());

        $this->post('/portal/logout');
        $this->post('/portal/login/verify', ['email' => self::CORREO_B, 'code' => '123456']);
        $this->assertGuest('patient');
    }
}

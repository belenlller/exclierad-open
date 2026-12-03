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
 * Cuenta preparada por otro (revisión del 28-nov-2026, segunda vuelta del portal).
 *
 * Antes: «Crear mi cuenta» con un correo nuevo creaba la cuenta al momento y daba el correo por
 * verificado sin probarlo; `addChannel` agregaba correos que luego servían para pedir código y entrar.
 * Con eso A creaba una cuenta (con su contraseña) usando el correo de C, o lo agregaba a la suya, y
 * cuando C reclamaba su expediente con su correo, el expediente caía en la cuenta que A controlaba.
 *
 * Ahora: la cuenta y la liga nacen solo al verificar el código enviado a ese correo, en el mismo
 * navegador que la pidió; un canal sin verificar no sirve para entrar ni recibe códigos, y si su dueño
 * real lo comprueba al crear su cuenta, el canal pasa a esa cuenta.
 *
 * Datos ficticios: correos en el dominio reservado `ejemplo.test`.
 */
class PortalCorreoNuevoVerificadoTest extends TestCase
{
    use BuildsPortalFixtures;
    use OpensResultPortal;
    use RefreshDatabase;

    private const CORREO_C = 'paciente.c@ejemplo.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalFixtures();
    }

    private function paciente(string $nombre, string $correo, string $nacimiento = '1985-05-05'): Patient
    {
        return $this->patient(['first_name' => $nombre, 'email' => $correo, 'birth_date' => $nacimiento]);
    }

    private function cuentaCon(string $correo, Patient $paciente, ?string $clave = null): PatientUser
    {
        $cuenta = PatientUser::create(['name' => $paciente->first_name, 'password' => $clave]);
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

    /** Sesión que deja el enlace tras el 2º factor (ResultPortalSession, acotada al estudio del token). */
    private function sesionDeEnlace(Patient $paciente): array
    {
        return $this->portalSessionFor($this->study($paciente));
    }

    private function fijarCodigo(string $correo, string $codigo): void
    {
        PatientLoginCode::where('channel_value', $correo)->latest('id')->firstOrFail()
            ->update(['code_hash' => Hash::make($codigo)]);
    }

    public function test_un_correo_nuevo_no_crea_la_cuenta_hasta_verificar_el_codigo(): void
    {
        $a = $this->paciente('Alberto', 'paciente.a@ejemplo.test');

        $this->withSession($this->sesionDeEnlace($a))
            ->post('/portal/crear-cuenta', [
                'email' => 'nuevo.a@ejemplo.test',
                'password' => 'clave-de-prueba-1', 'password_confirmation' => 'clave-de-prueba-1',
            ])
            ->assertRedirect(route('portal.login'));

        $this->assertGuest('patient');
        $this->assertSame(0, PatientUser::count(), 'La cuenta no nace antes de verificar el correo.');
        $this->assertSame(0, PatientUserChannel::count());
        $this->assertSame(0, PatientUserLink::count());
        $this->assertNull(PatientLoginCode::where('channel_value', 'nuevo.a@ejemplo.test')->sole()->patient_user_id);

        $this->fijarCodigo('nuevo.a@ejemplo.test', '123456');
        $this->post('/portal/login/verify', ['email' => 'nuevo.a@ejemplo.test', 'code' => '123456'])->assertRedirect();

        $canal = PatientUserChannel::where('value', 'nuevo.a@ejemplo.test')->sole();
        $this->assertNotNull($canal->verified_at);
        $cuenta = PatientUser::findOrFail($canal->patient_user_id);
        $this->assertAuthenticatedAs($cuenta, 'patient');
        $this->assertTrue(Hash::check('clave-de-prueba-1', $cuenta->password));
        $this->assertDatabaseHas('patient_user_links', [
            'patient_user_id' => $cuenta->id, 'patient_id' => $a->id, 'relationship' => 'self',
        ]);
        $this->assertTrue(AuditLog::where('action', 'PATIENT_ACCOUNT_CREATED')
            ->where('patient_id', $a->id)->where('model_id', $cuenta->id)->exists());
    }

    public function test_nadie_prepara_una_cuenta_con_el_correo_de_otro(): void
    {
        $a = $this->paciente('Alberto', 'paciente.a@ejemplo.test');
        $c = $this->paciente('Carla', self::CORREO_C, '1970-01-01');

        // A escribe el correo de C (que no tiene cuenta) y una contraseña suya.
        $this->withSession($this->sesionDeEnlace($a))
            ->post('/portal/crear-cuenta', [
                'email' => self::CORREO_C,
                'password' => 'clave-del-atacante', 'password_confirmation' => 'clave-del-atacante',
            ]);
        $this->post('/portal/login/password', ['email' => self::CORREO_C, 'password' => 'clave-del-atacante']);
        $this->assertGuest('patient');

        // Después C, en su propio navegador, crea su cuenta con su correo y lo verifica.
        $this->flushSession();
        $this->withSession($this->sesionDeEnlace($c))
            ->post('/portal/crear-cuenta', ['email' => self::CORREO_C]);
        $this->fijarCodigo(self::CORREO_C, '654321');
        $this->post('/portal/login/verify', ['email' => self::CORREO_C, 'code' => '654321']);

        $cuentaC = PatientUser::findOrFail(PatientUserChannel::where('value', self::CORREO_C)->sole()->patient_user_id);
        $this->assertAuthenticatedAs($cuentaC, 'patient');
        $this->assertSame([$c->id], $cuentaC->accessiblePatientIds(), 'La cuenta de C solo tiene el expediente de C.');
        $this->assertFalse($cuentaC->hasPassword(), 'La contraseña que escribió A no quedó en ninguna cuenta.');

        // La contraseña de A no abre nada.
        $this->post('/portal/logout');
        $this->post('/portal/login/password', ['email' => self::CORREO_C, 'password' => 'clave-del-atacante']);
        $this->assertGuest('patient');
    }

    public function test_un_canal_agregado_sin_verificar_no_sirve_para_entrar_y_su_dueno_lo_recupera(): void
    {
        $x = $this->paciente('Ximena', 'paciente.x@ejemplo.test');
        $cuentaX = $this->cuentaCon('paciente.x@ejemplo.test', $x, 'clave-de-x-1');
        $c = $this->paciente('Carla', self::CORREO_C, '1970-01-01');

        // X agrega a su cuenta el correo de C, sin comprobarlo.
        $this->actingAs($cuentaX, 'patient')->post('/portal/canales', ['type' => 'email', 'value' => self::CORREO_C]);
        $this->assertNull(PatientUserChannel::where('value', self::CORREO_C)->sole()->verified_at);
        $this->post('/portal/logout');

        // Ese canal no recibe códigos ni sirve con la contraseña de la cuenta.
        $this->post('/portal/login/code', ['email' => self::CORREO_C]);
        $this->assertSame(0, PatientLoginCode::where('channel_value', self::CORREO_C)->count());
        $this->post('/portal/login/password', ['email' => self::CORREO_C, 'password' => 'clave-de-x-1']);
        $this->assertGuest('patient');

        // C crea su cuenta con su correo y lo comprueba: el canal pasa a la cuenta de C.
        $this->flushSession();
        $this->withSession($this->sesionDeEnlace($c))
            ->post('/portal/crear-cuenta', ['email' => self::CORREO_C])
            ->assertRedirect(route('portal.login'));
        $this->assertDatabaseMissing('patient_user_links', ['patient_user_id' => $cuentaX->id, 'patient_id' => $c->id]);
        $this->fijarCodigo(self::CORREO_C, '777777');
        $this->post('/portal/login/verify', ['email' => self::CORREO_C, 'code' => '777777']);

        $canal = PatientUserChannel::where('value', self::CORREO_C)->sole();
        $this->assertNotSame($cuentaX->id, (int) $canal->patient_user_id);
        $this->assertNotNull($canal->verified_at);
        $this->assertAuthenticatedAs(PatientUser::findOrFail($canal->patient_user_id), 'patient');
        $this->assertSame([$c->id], PatientUser::findOrFail($canal->patient_user_id)->accessiblePatientIds());
        $this->assertSame([$x->id], $cuentaX->fresh()->accessiblePatientIds());
        $this->assertTrue(AuditLog::where('action', 'PATIENT_CHANNEL_RECLAIMED')->where('model_id', $canal->id)->exists());
    }

    public function test_el_codigo_de_alta_no_sirve_en_otro_navegador(): void
    {
        $a = $this->paciente('Alberto', 'paciente.a@ejemplo.test');

        $this->withSession($this->sesionDeEnlace($a))
            ->post('/portal/crear-cuenta', ['email' => 'nuevo.a@ejemplo.test']);

        // El código llega al correo, pero se usa en un navegador sin la solicitud de alta.
        $this->flushSession();
        $this->fijarCodigo('nuevo.a@ejemplo.test', '123456');
        $this->post('/portal/login/verify', ['email' => 'nuevo.a@ejemplo.test', 'code' => '123456']);

        $this->assertGuest('patient');
        $this->assertSame(0, PatientUser::count());
        $this->assertSame(0, PatientUserLink::count());
    }
}

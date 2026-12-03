<?php

namespace Tests\Feature;

use App\Models\Patient;
use App\Models\PatientLoginCode;
use App\Models\PatientUser;
use App\Models\PatientUserChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\Feature\Concerns\OpensResultPortal;
use Tests\TestCase;

/**
 * El alta con correo nuevo se puede reintentar sin perder lo capturado (revisión independiente del
 * 29-nov-2026, H6). Tras un código equivocado la pantalla ocultaba el campo del código, «Enviarme un
 * código» no mandaba nada a un correo sin cuenta y, a los diez minutos, había que repetir todo.
 */
class PortalAltaReintentarCodigoTest extends TestCase
{
    use BuildsPortalFixtures;
    use OpensResultPortal;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalFixtures();
    }

    private const CORREO = 'nuevo.a@ejemplo.test';

    public function test_codigo_equivocado_y_vencido_se_pide_otro_y_el_alta_termina(): void
    {
        $a = $this->patient(['first_name' => 'Alberto']);

        $this->withSession($this->portalSessionFor($this->study($a)))
            ->post('/portal/crear-cuenta', [
                'email' => self::CORREO, 'password' => 'clave-de-prueba-1', 'password_confirmation' => 'clave-de-prueba-1',
            ]);

        // Código equivocado: la pantalla sigue mostrando el campo del código para ese correo.
        $this->post('/portal/login/verify', ['email' => self::CORREO, 'code' => '000000'])
            ->assertRedirect(route('portal.login'))
            ->assertSessionHas('status', 'code_sent')
            ->assertSessionHas('otp_email', self::CORREO);

        // Pasan once minutos: el código venció. «Enviarme un código» manda otro al correo del alta pendiente.
        $this->travel(11)->minutes();
        $this->post('/portal/login/code', ['email' => self::CORREO])->assertSessionHas('status', 'code_sent');
        $this->assertSame(2, PatientLoginCode::where('channel_value', self::CORREO)->count());

        // El enlace (de un solo uso) sigue abierto en este navegador hasta que el alta termina: se puede volver a «Crear mi cuenta».
        $this->get('/portal/crear-cuenta')->assertOk();

        PatientLoginCode::where('channel_value', self::CORREO)->latest('id')->firstOrFail()
            ->update(['code_hash' => Hash::make('123456')]);
        $this->post('/portal/login/verify', ['email' => self::CORREO, 'code' => '123456']);

        $cuenta = PatientUser::findOrFail(PatientUserChannel::where('value', self::CORREO)->sole()->patient_user_id);
        $this->assertAuthenticatedAs($cuenta, 'patient');
        $this->assertTrue(Hash::check('clave-de-prueba-1', $cuenta->password), 'Lo capturado (la contraseña) no se perdió.');
    }
}

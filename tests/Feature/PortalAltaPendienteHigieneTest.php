<?php

namespace Tests\Feature;

use App\Models\Patient;
use App\Models\PatientLoginCode;
use App\Models\PatientUser;
use App\Models\PatientUserChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\Feature\Concerns\OpensResultPortal;
use Tests\TestCase;

/**
 * Higiene del alta pendiente (revisión independiente del 29-nov-2026, H8):
 *  - el alta pendiente (con el hash de la contraseña) se borra si en ese navegador entra otra cuenta;
 *  - el correo del código de alta dice que alguien pidió crear una cuenta con ese correo y que no se
 *    comparta el código;
 *  - el botón de agregar contacto se quita mientras no exista forma de verificar el contacto.
 */
class PortalAltaPendienteHigieneTest extends TestCase
{
    use BuildsPortalFixtures;
    use OpensResultPortal;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalFixtures();
    }

    private function pedirAlta(string $correo): void
    {
        $p = $this->patient(['first_name' => 'Alberto']);
        $this->withSession($this->portalSessionFor($this->study($p)))
            ->post('/portal/crear-cuenta', [
                'email' => $correo, 'password' => 'clave-de-prueba-1', 'password_confirmation' => 'clave-de-prueba-1',
            ]);
    }

    public function test_si_entra_otra_cuenta_en_ese_navegador_el_alta_pendiente_se_borra(): void
    {
        $otra = PatientUser::create(['name' => 'Otra']);
        PatientUserChannel::create([
            'patient_user_id' => $otra->id, 'type' => 'email', 'value' => 'otra@ejemplo.test',
            'verified_at' => now(), 'is_primary' => true,
        ]);

        $this->pedirAlta('nuevo@ejemplo.test');
        $this->assertNotNull(session('portal_alta_pendiente'));

        $this->post('/portal/login/code', ['email' => 'otra@ejemplo.test']);
        PatientLoginCode::where('channel_value', 'otra@ejemplo.test')->latest('id')->firstOrFail()
            ->update(['code_hash' => Hash::make('123456')]);
        $this->post('/portal/login/verify', ['email' => 'otra@ejemplo.test', 'code' => '123456']);

        $this->assertAuthenticatedAs($otra, 'patient');
        $this->assertNull(session('portal_alta_pendiente'), 'El hash de la contraseña del alta no se queda en la sesión de otra cuenta.');
    }

    public function test_el_correo_del_alta_dice_que_alguien_pidio_crear_una_cuenta_y_que_no_se_comparta(): void
    {
        $this->pedirAlta('nuevo@ejemplo.test');

        $mensajes = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $mensajes);
        $texto = $mensajes->first()->getOriginalMessage()->getTextBody();
        $this->assertStringContainsString('pidió crear una cuenta', $texto);
        $this->assertStringContainsString('No comparta este código', $texto);
    }

    public function test_el_portal_no_ofrece_agregar_un_contacto_que_no_se_puede_verificar(): void
    {
        $vista = (string) file_get_contents(resource_path('js/Pages/PortalHome.vue'));

        $this->assertStringNotContainsString("'/portal/canales'", $vista);
    }
}

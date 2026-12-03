<?php

namespace Tests\Feature;

use App\Models\PatientUser;
use App\Models\PatientUserChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Código de acceso al portal (segunda revisión independiente, 29-nov-2026):
 *  - el correo con el código de ACCESO (no solo el de alta) dice que no se comparta;
 *  - en la captura del código hay «Pedir otro código», sin recargar ni reescribir el correo.
 */
class PortalCodigoDeAccesoTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_correo_del_codigo_de_acceso_dice_que_no_se_comparta(): void
    {
        $cuenta = PatientUser::create(['name' => 'Cuenta Ficticia']);
        PatientUserChannel::create([
            'patient_user_id' => $cuenta->id, 'type' => 'email', 'value' => 'ficticio@ejemplo.test',
            'verified_at' => now(), 'is_primary' => true,
        ]);

        $this->post('/portal/login/code', ['email' => 'ficticio@ejemplo.test'])->assertRedirect(route('portal.login'));

        $mensajes = \Illuminate\Support\Facades\Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $mensajes);
        $texto = $mensajes->first()->getOriginalMessage()->getTextBody();
        $this->assertStringContainsString('código de acceso', $texto);
        $this->assertStringContainsString('No comparta este código', $texto);
    }

    public function test_la_captura_del_codigo_ofrece_pedir_otro_sin_reescribir_el_correo(): void
    {
        $vista = (string) file_get_contents(resource_path('js/Pages/PortalLogin.vue'));

        $this->assertStringContainsString('Pedir otro código', $vista);
        // El botón vive en la captura del código y reenvía al mismo correo (sendCode usa `email`, que sigue lleno).
        $this->assertMatchesRegularExpression('/<button v-if="codeSent"[^>]*@click="resendCode"[^>]*>Pedir otro código<\/button>/', $vista);
        $this->assertMatchesRegularExpression('/function resendCode\(\) \{[^}]*sendCode\(\);/s', $vista);
    }
}

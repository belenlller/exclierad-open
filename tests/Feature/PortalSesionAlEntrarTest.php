<?php

namespace Tests\Feature;

use App\Models\PatientLoginCode;
use App\Models\PatientUser;
use App\Models\PatientUserChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Entrar a la cuenta del portal (código o contraseña) no deja «recordarme» (revisión del 28-nov-2026,
 * como en otro sistema de la familia).
 *
 *  - `login($cuenta, true)` dejaba una cookie de años: en un equipo compartido, el siguiente entraba
 *    al historial ajeno sin código ni contraseña. Esta parte falla con el código anterior.
 *  - El id de sesión cambia al entrar (contra la fijación de sesión). Eso ya lo hacía `login()`
 *    (SessionGuard::updateSession regenera); se deja comprobado para que no se pierda.
 */
class PortalSesionAlEntrarTest extends TestCase
{
    use RefreshDatabase;

    private const CORREO = 'paciente.sesion@ejemplo.test';

    private function cuenta(?string $clave = null): PatientUser
    {
        $cuenta = PatientUser::create(['name' => 'Paciente Ficticio', 'password' => $clave]);
        PatientUserChannel::create([
            'patient_user_id' => $cuenta->id, 'type' => 'email', 'value' => self::CORREO,
            'verified_at' => now(), 'is_primary' => true,
        ]);

        return $cuenta;
    }

    /** Id de sesión que un tercero dejó fijado en el navegador antes de que el paciente entrara. */
    private const ID_FIJADO = 'IdFijadoDeAntemanoPorUnTercero0000000000';

    /** El id de sesión que la respuesta deja en la cookie (descifrada). */
    private function idEnCookie(\Illuminate\Testing\TestResponse $respuesta): ?string
    {
        return $respuesta->getCookie(config('session.cookie'))?->getValue();
    }

    public function test_entrar_con_codigo_regenera_la_sesion_y_no_deja_recordarme(): void
    {
        $cuenta = $this->cuenta();
        $this->withCookie(config('session.cookie'), self::ID_FIJADO);

        // Control: pedir el código no inicia sesión y conserva el id fijado (si no, la prueba no distinguiría).
        $control = $this->post('/portal/login/code', ['email' => self::CORREO]);
        $this->assertSame(self::ID_FIJADO, $this->idEnCookie($control));

        PatientLoginCode::latest('id')->firstOrFail()->update(['code_hash' => Hash::make('123456')]);
        $respuesta = $this->post('/portal/login/verify', ['email' => self::CORREO, 'code' => '123456']);

        $this->assertAuthenticatedAs($cuenta, 'patient');
        $this->assertNotNull($this->idEnCookie($respuesta));
        $this->assertNotSame(self::ID_FIJADO, $this->idEnCookie($respuesta), 'El id de sesión debe cambiar al entrar.');
        $respuesta->assertCookieMissing(Auth::guard('patient')->getRecallerName());
        // (El remember_token sí cambia aquí: es la primera prueba del correo, que cierra las demás sesiones.)
    }

    public function test_entrar_con_contrasena_regenera_la_sesion_y_no_deja_recordarme(): void
    {
        $cuenta = $this->cuenta('clave-de-prueba-1');
        $this->withCookie(config('session.cookie'), self::ID_FIJADO);

        $control = $this->get('/portal/login');
        $this->assertSame(self::ID_FIJADO, $this->idEnCookie($control));

        $respuesta = $this->post('/portal/login/password', ['email' => self::CORREO, 'password' => 'clave-de-prueba-1']);

        $this->assertAuthenticatedAs($cuenta, 'patient');
        $this->assertNotNull($this->idEnCookie($respuesta));
        $this->assertNotSame(self::ID_FIJADO, $this->idEnCookie($respuesta), 'El id de sesión debe cambiar al entrar.');
        $respuesta->assertCookieMissing(Auth::guard('patient')->getRecallerName());
        $this->assertNull($cuenta->fresh()->remember_token);
    }
}

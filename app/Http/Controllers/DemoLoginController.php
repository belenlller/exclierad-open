<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Support\DemoAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Acceso rápido de DEMOSTRACIÓN (POST /demo-login). El cliente solo manda la clave del perfil;
 * el servidor resuelve la cuenta demo (users.is_demo) que lo representa, inicia sesión, regenera
 * la sesión y deja rastro en audit_log. Nunca viajan correos ni contraseñas al navegador.
 *
 * 404 si la base está en vivo (`clinic_live`) o si los accesos rápidos están apagados: la ruta
 * "no existe" fuera del modo demostración. Throttle en la ruta.
 */
class DemoLoginController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        abort_unless(DemoAccess::quickAccessEnabled(), 404);

        $data = $request->validate([
            'profile' => ['required', 'string', Rule::in(array_keys(DemoAccess::PROFILES))],
        ]);

        $user = DemoAccess::accountFor($data['profile']);
        abort_if($user === null, 404);

        Auth::login($user); // sin "recordarme": la sesión demo muere con el navegador
        $request->session()->regenerate();

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'DEMO_LOGIN',
            'description' => 'Acceso rápido de demostración: perfil '.DemoAccess::PROFILES[$data['profile']]['label'].'.',
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->intended('/dashboard');
    }
}

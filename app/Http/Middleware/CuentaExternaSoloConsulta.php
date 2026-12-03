<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\AccountScope;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * MF-04: barrera del lado del servidor para las cuentas EXTERNAS (AccountScope: Dependencia y, desde
 * MF-03, Médico referente). Dentro
 * de la zona autenticada solo llegan a una lista CERRADA de rutas: su tablero, su cuenta, la bandeja de
 * Procedimientos en consulta, la búsqueda de pacientes y el PDF del reporte. Todo lo demás da 403
 * aunque un gate, una plantilla de rol o un override lo abran (visor, DICOM, etiquetas, correo,
 * expediente quirúrgico, IA…). Lo que sí ven lo acota AccountScope a sus propios estudios.
 */
class CuentaExternaSoloConsulta
{
    public const PERMITIDAS = [
        // Su sesión: salir, unidad activa, su correo y su contraseña, su tablero.
        'login',
        'logout',
        'ui.active-branch',
        'dashboard',
        'dashboard.widgets',
        'dashboard.widgets.reset',
        'settings.index',
        'settings.profile',
        'settings.password',
        // Procedimientos en consulta (acotado por AccountScope) y su PDF (StudyPolicy::viewResults).
        'procedures.index',
        'interpretations.index',
        'interpretations.legacy',
        'interpretations.patients-search',
        'interpretations.pdf',
        'studies.interpretations.pdf',
    ];

    /**
     * Numerales 14 y 66: las rutas de imágenes del médico referente pasan esta barrera solo para la cuenta
     * Médico referente. Si el centro no lo activó o se le retiró, el `can:ver-imagenes-referente` de la
     * ruta da 403 igual; y la Dependencia nunca llega a ellas.
     */
    private function referrerImaging(User $user, ?string $routeName): bool
    {
        return \App\Support\ReferrerImaging::isReferrer($user) && is_string($routeName)
            && str_starts_with($routeName, 'referente.imagenes.');
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();
        if (! $user instanceof User || ! AccountScope::restricted($user)) {
            return $next($request);
        }

        $route = $request->route();
        // Solo la zona autenticada: las páginas públicas (sitio, portal de resultados) no cambian.
        if ($route === null || ! in_array('auth', $route->gatherMiddleware(), true)) {
            return $next($request);
        }

        abort_unless(in_array($route->getName(), self::PERMITIDAS, true) || $this->referrerImaging($user, $route->getName()), 403,
            'Esta cuenta solo consulta los resultados de sus propios estudios.');

        return $next($request);
    }
}

<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuerza en backend el interruptor «Residente IA» de Configuración (`residente_ia_enabled`, apagado por
 * omisión): apagado, la ruta del Residente responde 404 aunque se invoque directamente y no se llama al
 * proveedor de IA. El interruptor también oculta la pestaña en la interfaz. Mismo patrón que
 * EnsureIlustracionEnabled.
 */
class EnsureResidenteEnabled
{
    public const FLAG = 'residente_ia_enabled';

    /** Valor si el ajuste aún no existe: apagado, como lo leen Configuración y la pestaña (ViewAccess). */
    public const DEFAULT = false;

    public static function enabled(): bool
    {
        return (bool) Setting::get(self::FLAG, self::DEFAULT);
    }

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(self::enabled(), 404);

        return $next($request);
    }
}

<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * BX-22 (decisión de producto, 2026-10-24): el Capturista «captura los datos que el Admin le pide, pero no puede
 * editar, borrar o modificar cosas en el sistema, solo captura».
 *
 * Barrera del lado del servidor, por encima de los gates: para el Capturista toda escritura está
 * negada salvo una lista CERRADA de altas (y lo de su propia sesión). Lo que no esté aquí da 403,
 * aunque una plantilla de rol o un override le abra la capacidad en la UI. Las altas de catálogos,
 * pacientes y proveedores son «guardar o actualizar» (`updateOrCreate` por `id`): con un `id`
 * presente es una modificación y también se niega.
 *
 * BX-26 (decisión de producto, 2026-10-24): conserva Catálogos e Inventarios en modo solo alta; Procedimientos y
 * Biopsias le quedan cerrados, también en consulta (los gates ya no lo incluyen; ver AppServiceProvider).
 */
class CapturistaSoloCaptura
{
    /** Escrituras permitidas al Capturista (nombres de ruta). Todo lo demás, 403. */
    public const PERMITIDAS = [
        // Su sesión: salir, unidad activa, su correo y su contraseña, su tablero y sus borradores.
        'logout',
        'ui.active-branch',
        'settings.profile',
        'settings.password',
        'dashboard.widgets',
        'dashboard.widgets.reset',
        'drafts.store',
        'drafts.destroy',
        'pinned-patients.store',
        'pinned-patients.update',
        'pinned-patients.destroy',
        // Subida directa al disco local (URL firmada) que usan los adjuntos.
        'storage.local.upload',
        // Pacientes y expediente: alta, búsqueda de duplicados, lectura de la identificación y CURP.
        'patients.store',
        'patients.quick',
        'patients.duplicates',
        'patients.scan-id',
        'identity.validate-curp',
        'expediente.allergies.store',
        'expediente.antecedents.store',
        'expediente.files.store',
        // Agenda y Lista de trabajo: citas, bloqueos, estudios y archivos de la solicitud.
        'agenda.store',
        'agenda.blocks.store',
        'agendaqx.store',
        'studies.store',
        'studies.request-files.store',
        // Catálogos (sin usuarios ni unidades).
        'catalogs.services.store',
        'catalogs.payers.store',
        'catalogs.equipment.store',
        'catalogs.operating-rooms.store',
        'catalogs.staff.store',
        // Inventario: altas y entradas de material (el traspaso y el estado de una orden son cambios).
        'inventory.materials.store',
        'inventory.stock.add',
        'inventory.suppliers.store',
        'inventory.warehouses.store',
        'inventory.po.store',
        'ceye.loads.store',
        'ward.beds.store',
        'ward.carts.store',
        // Hemodiálisis: agendar esquemas y sesiones (mover o cancelar, no).
        'hemodialisis.schedules.store',
        'hemodialisis.sessions.store',
    ];

    /** Altas que también actualizan cuando llega un `id`: para el Capturista solo sirven sin él. */
    private const ALTA_O_CAMBIO = [
        'patients.store',
        'catalogs.services.store',
        'catalogs.payers.store',
        'catalogs.equipment.store',
        'catalogs.operating-rooms.store',
        'catalogs.staff.store',
        'inventory.suppliers.store',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();

        if (! $user instanceof User || $user->role !== UserRole::CAPTURISTA || self::esLectura($request)) {
            return $next($request);
        }

        $name = $request->route()?->getName();
        abort_unless($name !== null && in_array($name, self::PERMITIDAS, true), 403,
            'El perfil de captura solo da de alta registros; no modifica ni borra.');
        abort_if(in_array($name, self::ALTA_O_CAMBIO, true) && $request->filled('id'), 403,
            'El perfil de captura no modifica registros existentes.');

        return $next($request);
    }

    private static function esLectura(Request $request): bool
    {
        return in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true);
    }
}

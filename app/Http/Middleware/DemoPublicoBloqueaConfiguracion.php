<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\PublicDemo;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Demo público (DEMO_PUBLICO=true), segunda revisión de seguridad 2.0: ningún visitante sale del demo ni lo
 * estropea para los demás. El acceso rápido «Dirección» es Administrador: sin este candado daba de alta una
 * cuenta normal (sin topes), declaraba la base en vivo (los accesos rápidos desaparecían para todos y no se
 * regresaba desde la pantalla) o desactivaba y renombraba las cuentas demo.
 *
 * Para toda cuenta a la que aplica el demo público (PublicDemo::appliesTo: todas salvo DEMO_PUBLICO_ADMINS),
 * las escrituras de las rutas de BLOQUEADAS dan 403. Las pantallas se siguen viendo (solo lectura) y avisan
 * (AVISO_EN, prop `publicDemoNotice`). Lo demás del demo (pacientes, agenda, estudios, informes, catálogos de
 * servicios) sigue abierto: es lo que el visitante viene a probar. Ver la nota de diseño interna.
 *
 * Corre antes de resolver los modelos de la ruta (lista de prioridad en bootstrap/app.php): un id que no
 * existe también da 403, sin decir si existe.
 */
class DemoPublicoBloqueaConfiguracion
{
    public const MENSAJE = 'En la demostración pública esta acción está deshabilitada.';

    /** Escrituras cerradas en el demo público (nombres de ruta). */
    public const BLOQUEADAS = [
        // Cuentas: alta y edición (incluye contraseña, activar o desactivar y firma), PIN, la propia cuenta
        // (el acceso rápido encuentra la cuenta demo por su correo) y su firma, que sale en los informes de todos.
        'settings.users.store',
        'catalogs.users.store',
        'catalogs.users.pin',
        'settings.profile',
        'settings.password',
        'settings.signature',
        'settings.signature.destroy',
        // Permisos por usuario, por rol (grupo) y copia de permisos; imágenes del médico referente.
        'settings.users.permissions',
        'settings.roles.permissions',
        'settings.permissions.copy',
        'settings.users.referrer-imaging',
        'settings.referrer-imaging',
        // Interruptor demo / en vivo y accesos rápidos.
        'settings.demo',
        // Configuración de la instalación: región, módulos, Procedimientos, Biopsias, empresa, datos
        // sanitarios, seguridad de acceso (sesión única, vigencia de contraseña), visor y tablero por rol.
        'settings.region',
        'settings.system',
        'settings.procedures',
        'settings.biopsias',
        // Ilustración para paciente: un visitante no la apaga para los demás.
        'settings.ilustracion',
        'settings.company',
        'settings.sanitary',
        'settings.access-policy',
        'settings.viewer.update',
        'dashboard.role-defaults',
        // Directorio LDAP: mapeos, prueba de conexión y sincronización (crean y cambian cuentas).
        'settings.directory.mappings.store',
        'settings.directory.mappings.destroy',
        'settings.directory.test',
        'settings.directory.sync',
        // HL7: sistemas destino, códigos y reenvío.
        'hl7.endpoints.store',
        'hl7.endpoints.update',
        'hl7.codes.store',
        'hl7.codes.destroy',
        'hl7.messages.resend',
        // DICOM / PACS: PACS, AE de la unidad y equipos.
        'dicom.pacs.save',
        'dicom.branch.update',
        'dicom.equipment.store',
        'dicom.equipment.update',
        'dicom.equipment.destroy',
        // Unidades (sedes y sus módulos) y formas de pago de la instalación.
        'catalogs.branches.store',
        'catalogs.payment-methods.update',
        // Facturación: emisores y sus CSD.
        'emisores.update',
        'emisores.csd',
        // Documentos legales (consentimientos y avisos que firman todos).
        'legals.update',
        // Configuración de informes: formato, doble lectura, firmas por servicio y avisos al médico remitente.
        'informes.formato.update',
        'informes.doble-lectura',
        'informes.signatures.config',
        'informes.referrer-emails.update',
        // Créditos de IA: la recarga manual quitaría el tope de gasto en IA.
        'ai-credits.recharge',
        'ai-credits.stripe-intent',
    ];

    /** Pantallas (GET) donde se avisa que en el demo público esos cambios están deshabilitados. */
    public const AVISO_EN = [
        'settings.index',
        'settings.directory',
        'catalogs.index',
        'dicom.index',
        'hl7.index',
        'emisores.index',
        'legals.index',
        'informes.plantillas',
        'informes.formato',
        'informes.referrer-emails',
        'ai-credits.index',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        $user = Auth::guard('web')->user();
        if ($user instanceof User && PublicDemo::appliesTo($user)
            && in_array($request->route()?->getName(), self::BLOQUEADAS, true)) {
            abort(403, self::MENSAJE);
        }

        return $next($request);
    }

    /** ¿La pantalla actual lleva el aviso? (prop compartida `publicDemoNotice`) */
    public static function avisoEn(Request $request, ?User $user): bool
    {
        return PublicDemo::appliesTo($user) && in_array($request->route()?->getName(), self::AVISO_EN, true);
    }
}

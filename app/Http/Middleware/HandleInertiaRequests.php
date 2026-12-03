<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        // Solo el STAFF (guard web, modelo User) alimenta gates/caps. Si el request lleva
        // una cuenta de paciente (guard 'patient', PatientUser) o es invitado, $user es null:
        // así los Gates tipados `fn (User $u)` nunca reciben un PatientUser (portal del paciente).
        $user = $request->user() instanceof \App\Models\User ? $request->user() : null;

        return [
            ...parent::share($request),
            // Marca resuelta (config/brand.php + ajuste company_name): textos, logotipos y colores
            // públicos. Fuente única para Vue (composable useBrand); nada sensible.
            'brand' => fn () => \App\Support\Brand::shared(),
            // Terminología de la instancia (config/terminologia.php): solo las claves que cambian;
            // un centro de imagen recibe un objeto vacío y ve los textos de siempre (composable useTerms).
            'terms' => fn () => (object) \App\Support\Terms::overrides(),
            // Red de demostración (DEMO_RED): leyenda, «Acerca de este demo» y avisos de validación simulada.
            'demoRed' => fn () => \App\Support\DemoLegend::shared(),
            // Demo público: en las pantallas de cuentas y configuración, aviso de que esos cambios están
            // deshabilitados (el candado real es DemoPublicoBloqueaConfiguracion).
            'publicDemoNotice' => fn () => DemoPublicoBloqueaConfiguracion::avisoEn($request, $user),
            // Demo público: aviso de demostración en toda la app y en el acceso (próxima limpieza, créditos, nodo DICOM).
            'demoPublico' => fn () => \App\Support\PublicDemoNotice::shared(),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role?->value ?? $user->role,
                    // Fuente única de la etiqueta de rol: evita mapas duplicados en Vue.
                    'role_label' => $user->role?->label() ?? 'Personal',
                    'branch_id' => $user->branch_id,
                    // Matriz 2, renglón 15: accesos temporales vigentes (el menú muestra «Compartidos conmigo»).
                    'shared_studies' => \App\Models\StudyAccessGrant::active()->where('user_id', $user->id)->count(),
                ] : null,
                // Permisos por rol (C-2) para ocultar en la UI lo que el usuario no puede hacer.
                // La seguridad real vive en el backend (middleware can: + Gate); esto es solo UX.
                'can' => $user ? [
                    'es_admin' => $user->can('es-admin'),
                    'catalogos' => $user->can('gestionar-catalogos'),
                    'finanzas' => $user->can('ver-finanzas'),
                    'reportes' => $user->can('ver-reportes'),
                    'marketing' => $user->can('gestionar-marketing'),
                    'legales' => $user->can('gestionar-legales'),
                    'inventario' => $user->can('gestionar-inventario'),
                    'cobrar' => $user->can('cobrar'),
                    'corte' => $user->can('ver-corte'),
                    'facturar' => $user->can('facturar'),
                    'gestionar_facturacion' => $user->can('gestionar-facturacion'),
                    'dicom' => $user->can('gestionar-dicom'),
                    'creditos' => $user->can('ver-creditos'),
                    'aprobar_interpretacion' => $user->can('aprobar-interpretacion'),
                    'todas_sucursales' => $user->can('ver-todas-sucursales'),
                    // Acceso por pantalla (matriz 2026-06-18, PDF de cambios)
                    'agenda' => $user->can('ver-agenda'),
                    'agenda_qx' => $user->can('ver-agenda-qx'),
                    'worklist' => $user->can('ver-worklist'),
                    'pacientes' => $user->can('ver-pacientes'),
                    'fijar_pacientes' => $user->can('fijar-pacientes'),
                    'interpretaciones' => $user->can('ver-interpretaciones'),
                    // Consultar e imprimir lo aprobado (Recepción incluida) y redactar el reporte.
                    'consultar_interpretaciones' => $user->can('consultar-interpretaciones'),
                    'escribir_interpretacion' => $user->can('escribir-interpretacion'),
                    'escribir_preliminar' => $user->can('escribir-preliminar'),
                    'apoyo_radiologia' => $user->can('apoyo-radiologia'),
                    // Acciones transversales: el capturista NO edita ni elimina (perfil solo-agregar).
                    'editar' => $user->can('editar'),
                    'eliminar' => $user->can('eliminar'),
                    // Paridad con el viejo: lo registrado o cobrado y la cancelación, solo el Administrador.
                    'editar_estudio_registrado' => $user->can('editar-estudio-registrado'),
                    'cancelar_estudio' => $user->can('cancelar-estudio'),
                    'editar_citas' => $user->can('editar-citas'),
                    'entregar_resultados' => $user->can('entregar-resultados'),
                    // Unificación de expedientes duplicados (feat/pacientes).
                    'unificar_pacientes' => $user->can('unificar-pacientes'),
                    // PACS: visor y expediente radiológico; bandeja de ligado.
                    'ver_imagenes' => $user->can('ver-imagenes'),
                    // Médico referente: imágenes de lo que envió (permiso propio, apagado por omisión).
                    'ver_imagenes_referente' => $user->can('ver-imagenes-referente'),
                    'revisar_pacs' => \App\Support\ViewAccess::allows($user, 'menu.pacs'), // PA-15: apagado por omisión
                ] : [],
                // Visibilidad efectiva (ver) por usuario/rol — usada por menú y pestañas.
                'views' => \App\Support\ViewAccess::for($user),
                // Capacidades efectivas { ver, crear, editar, eliminar } por vista — gatean botones.
                'caps' => \App\Support\ViewAccess::capabilities($user),
                // ¿Ve todas las unidades? Decide si se muestra el selector de Unidad (si no, casado).
                'sees_all_branches' => $user ? $user->seesAllBranches() : false,
            ],
            // Ajustes de instalación (feature flags + región) para que la UI muestre/oculte
            // módulos (separación RIS/LIS). La seguridad real vive en el backend (middleware
            // feature.worklist); esto es solo para el menú lateral y la página de Configuración.
            'settings' => [
                'worklist_enabled' => (bool) \App\Models\Setting::get('worklist_enabled', true),
                'quirofano_enabled' => (bool) \App\Models\Setting::get('quirofano_enabled', false),
                'expediente_qx_enabled' => (bool) \App\Models\Setting::get('expediente_qx_enabled', false),
                'inventario_avanzado_enabled' => (bool) \App\Models\Setting::get('inventario_avanzado_enabled', false),
                'country' => \App\Models\Setting::get('country', 'MX'),
                'language' => \App\Models\Setting::get('language', 'es'),
                // Perfil de la App Procedimientos (qué tabs se muestran).
                'proc_radiologia' => (bool) \App\Models\Setting::get('proc_radiologia', true),
                'proc_hospitalario' => (bool) \App\Models\Setting::get('proc_hospitalario', false),
            ],
            // Unidades para el selector global de la barra superior (solo si ve todas).
            'branches' => ($user && $user->seesAllBranches())
                ? \App\Models\Branch::orderBy('name')->get(['id', 'name'])
                : [],
            // Selector global de unidad (BranchSelector): las unidades que la persona puede elegir (las
            // inactivas, como una sede histórica, solo para consultar) y la activa de la sesión ('' = todas;
            // quien no ve todas siempre está en la suya).
            'branchScope' => fn () => $user ? self::branchScope($request, $user) : null,
            // Mensajes flash (ej. confirmación neutra de recuperación de contraseña).
            'flash' => [
                'status' => fn () => $request->session()->get('status'),
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
            // Un texto por campo (como Inertia): con el arreglo de Laravel la pantalla pintaba
            // `[ "El paciente no tiene correo registrado." ]` (BX-15). Varios mensajes se unen.
            'errors' => $request->session()->get('errors')
                ? array_map(fn (array $messages) => implode(' ', $messages),
                    $request->session()->get('errors')->getBag('default')->getMessages())
                : (object) [],
        ];
    }

    /** @return array{branches: array<int, array<string, mixed>>, active_id: int|string|null, sees_all: bool} */
    private static function branchScope(Request $request, \App\Models\User $user): array
    {
        $seesAll = $user->seesAllBranches();
        $branches = \App\Models\Branch::visibleTo($user)->orderByDesc('active')->ordered()
            ->get(['id', 'code', 'name', 'short_name', 'logo_path', 'is_main', 'active', 'modules'])
            ->map(fn ($b) => [
                'id' => $b->id, 'code' => $b->code, 'name' => $b->name,
                'short_name' => $b->displayShortName(), 'logo_url' => $b->logo_path ? asset($b->logo_path) : null,
                'is_main' => $b->is_main,
                // Inactiva = histórica: se consulta (historial, reportes, visor), no se opera.
                'active' => $b->active,
                // Módulos encendidos en la unidad (para ocultar, p. ej., «Cobrar» en una sede sin caja).
                'modules' => $b->enabledModules(),
            ])->values()->all();

        if (! $seesAll) {
            $active = $user->branch_id;
        } else {
            $active = $request->hasSession() ? $request->session()->get('active_branch_id') : null;
            // Una selección que ya no existe (unidad borrada o fuera de su alcance) se trata como «todas».
            if ($active !== null && $active !== '' && ! in_array((int) $active, array_column($branches, 'id'), true)) {
                $active = '';
            }
            $active = ($active === null || $active === '') ? '' : (int) $active;
        }

        return ['branches' => $branches, 'active_id' => $active, 'sees_all' => $seesAll];
    }
}

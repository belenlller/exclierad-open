<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\RoleViewSetting;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserViewOverride;
use App\Support\DemoAccess;
use App\Support\SurgicalModules;
use App\Support\Terms;
use App\Support\UserSignature;
use App\Support\ViewRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;

/**
 * Zona de Configuración: datos del usuario, región y ajustes del sistema
 * (feature flags que separan RIS/LIS por instalación).
 */
class SettingsController extends Controller
{
    use Concerns\ManagesUserAccounts;

    public function index(Request $request)
    {
        $user = $request->user();

        return Inertia::render('Settings', [
            // Seguridad de acceso (matriz 2, renglones 5 y 8) y días que le quedan a la contraseña propia.
            'accessPolicy' => \App\Domain\Access\AccessPolicy::forSettings(),
            'passwordDaysLeft' => \App\Domain\Access\AccessPolicy::passwordDaysLeft($user),
            // Tarjeta Usuario
            'profile' => [
                'name' => $user->name,
                'email' => $user->email,
                'role_label' => $user->role?->label() ?? 'Personal',
                // Firma digitalizada (MF-01): la sube el propio médico que firma reportes.
                'can_sign' => $user->can('aprobar-interpretacion'),
                'has_signature' => UserSignature::exists($user),
                'signature_url' => UserSignature::exists($user) ? route('users.signature.show', $user->id) : null,
            ],
            // Tarjeta Región + Configuración del Sistema (compartidas globalmente vía
            // HandleInertiaRequests; aquí van explícitas para la página).
            'region' => [
                'country' => Setting::get('country', 'MX'),
                'language' => Setting::get('language', 'es'),
            ],
            'system' => [
                'worklist_enabled' => (bool) Setting::get('worklist_enabled', true),
                // En un centro sin imagen (terminología: hemodiálisis) DICOM / Worklist no existe: la
                // tarjeta lo muestra apagado aunque el ajuste diga otra cosa.
                'worklist_applies' => ! in_array('menu.dicom', Terms::hiddenViews(), true),
                'quirofano_enabled' => (bool) Setting::get('quirofano_enabled', false),
                'expediente_qx_enabled' => (bool) Setting::get('expediente_qx_enabled', false),
                'inventario_avanzado_enabled' => (bool) Setting::get('inventario_avanzado_enabled', false),
                'residente_ia_enabled' => (bool) Setting::get('residente_ia_enabled', false),
                // Módulos quirúrgicos/hospitalarios: ocultos en el demo RIS-PACS (ver config/modules.php).
                'surgical_visible' => SurgicalModules::settingsVisible(),
                // Biopsias: bandera propia, encendida por defecto (se cambia en updateBiopsias).
                'biopsias_enabled' => (bool) Setting::get('biopsias_enabled', true),
                // Ilustración para paciente (mastografía): encendida por omisión (updateIlustracion).
                'ilustracion_enabled' => \App\Http\Middleware\EnsureIlustracionEnabled::enabled(),
            ],
            // Modo demostración vs. base en vivo (App\Support\DemoAccess). Solo admin lo cambia.
            'demo' => [
                'clinic_live' => DemoAccess::clinicLive(),
                'quick_access_enabled' => (bool) Setting::get(DemoAccess::QUICK_ACCESS, true),
                // ¿Hay un administrador propio (no demo) activo? Requisito para declarar la base en vivo.
                'has_real_admin' => User::where('role', UserRole::ADMIN)->where('active', true)
                    ->where('is_demo', false)->exists(),
            ],
            // Tarjeta "App Procedimientos": perfil de tabs (Radiología / Hospitalario).
            'procedures' => [
                'proc_radiologia' => (bool) Setting::get('proc_radiologia', true),
                'proc_hospitalario' => (bool) Setting::get('proc_hospitalario', false),
            ],
            // Datos de la empresa (unidad médica): branding y fiscales.
            'company' => [
                // Nombre del centro: el ajuste si existe; si no, el de la marca (config/brand.php).
                'name' => Setting::get('company_name', config('brand.clinic_name')),
                'rfc' => Setting::get('company_rfc', ''),
                // Sin ajuste propio, lo que dice la marca (así un demo de prospecto no se ve vacío).
                'address' => Setting::get('company_address') ?: (string) brand('address', ''),
                'phone' => Setting::get('company_phone') ?: (string) brand('contact_phone', ''),
                'logo_url' => Setting::get('company_logo_path')
                    ? Storage::disk('public')->url(Setting::get('company_logo_path'))
                    : (brand('logo_url') ?: null),
            ],
            // Datos sanitarios (COFEPRIS) por sede activa, con sus avisos de vencimiento.
            'sanitary' => \App\Http\Controllers\SanitaryDataController::forSettings(),
            'canEditSanitary' => $user->can('gestionar-datos-sanitarios'),
            // Solo el admin puede tocar región y sistema.
            'isAdmin' => $isAdmin = ($user->role?->value ?? $user->role) === UserRole::ADMIN->value,
            // ── Usuarios y permisos (solo admin) ──
            'users' => $isAdmin ? User::with('branch:id,name')->orderBy('name')->get()->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'username' => $u->username,
                'email' => $u->email,
                'role' => $u->role?->value ?? $u->role,
                'role_label' => $u->role?->label() ?? 'Personal',
                'branch_id' => $u->branch_id,
                'branch' => $u->branch?->name,
                'payer_id' => $u->payer_id,
                'doctor_id' => $u->doctor_id,
                'pin' => $u->pin,
                'show_kpis' => (bool) $u->show_kpis,
                'active' => (bool) $u->active,
                'professional_id' => $u->professional_id,
                'specialty' => $u->specialty,
                'specialty_professional_id' => $u->specialty_professional_id,
                'has_signature' => $hasSignature = UserSignature::exists($u),
                'signature_url' => $hasSignature ? route('users.signature.show', $u->id) : null,
            ]) : [],
            'branches' => $isAdmin ? Branch::orderBy('name')->get(['id', 'name']) : [],
            // Convenio de la cuenta Dependencia (MF-04).
            'payers' => $isAdmin ? \App\Models\Payer::orderBy('name')->get(['id', 'name', 'active']) : [],
            // Ficha de médico que envía de la cuenta Médico referente (MF-03).
            'referringDoctors' => $isAdmin ? \App\Models\Doctor::where('active', true)->orderBy('name')->get(['id', 'name']) : [],
            // Imágenes para el médico referente (numerales 14 y 66): interruptor del centro y retiro por médico.
            'referrerImaging' => $isAdmin ? \App\Http\Controllers\Referente\ReferrerImagingSettingsController::forSettings() : null,
            'roles' => collect(UserRole::cases())->map(fn ($r) => ['value' => $r->value, 'label' => $r->label()]),
            // Registro de vistas agrupado + estado actual de plantillas por rol y overrides por usuario.
            'viewGroups' => $isAdmin ? $this->viewGroups() : [],
            // Plantillas/overrides keyed por "view_key|capability".
            'roleViewSettings' => $isAdmin ? RoleViewSetting::all()
                ->groupBy('role')->map(fn ($rows) => $rows->mapWithKeys(fn ($r) => [$r->view_key . '|' . $r->capability => (bool) $r->enabled])) : [],
            'userViewOverrides' => $isAdmin ? UserViewOverride::all()
                ->groupBy('user_id')->map(fn ($rows) => $rows->mapWithKeys(fn ($r) => [$r->view_key . '|' . $r->capability => (bool) $r->enabled])) : [],
            // Línea base por rol y capacidad (para mostrar el valor efectivo cuando "Hereda").
            'roleBaselines' => $isAdmin ? $this->roleBaselines() : [],
        ]);
    }

    /** Vistas del registro agrupadas por su grupo, con sus capacidades soportadas. */
    private function viewGroups(): array
    {
        $groups = [];
        $surgicalVisible = SurgicalModules::settingsVisible();
        $hidden = Terms::hiddenViews();
        foreach (ViewRegistry::all() as $v) {
            // Vistas que no existen en este tipo de centro (DICOM, PACS… en hemodiálisis): fuera del editor.
            if (in_array($v['key'], $hidden, true)) {
                continue;
            }
            // Vistas de módulos quirúrgicos: fuera del editor mientras estén ocultos (demo RIS-PACS).
            if (! $surgicalVisible && SurgicalModules::isSurgicalFeature($v['feature'])) {
                continue;
            }
            $groups[$v['group']][] = [
                'key' => $v['key'], 'label' => $v['label'],
                'feature' => $v['feature'], 'sensitive' => $v['sensitive'] ?? false,
                'caps' => ViewRegistry::capsFor($v['key']),
            ];
        }

        return collect($groups)->map(fn ($views, $group) => ['group' => $group, 'views' => $views])->values()->all();
    }

    /** Para cada rol: línea base por (vista|capacidad), sin plantilla ni override. */
    private function roleBaselines(): array
    {
        $gate = fn ($probe, $g) => $g === null || \Illuminate\Support\Facades\Gate::forUser($probe)->allows($g);
        $out = [];
        foreach (UserRole::cases() as $role) {
            $probe = new User();
            $probe->role = $role;
            $map = [];
            foreach (ViewRegistry::all() as $v) {
                $verB = $gate($probe, $v['gate']);
                foreach (ViewRegistry::capsFor($v['key']) as $cap) {
                    $base = match ($cap) {
                        'ver' => $verB,
                        'crear' => $verB,
                        'editar' => $gate($probe, 'editar'),
                        'eliminar' => $gate($probe, 'eliminar'),
                        default => false,
                    };
                    // crear/editar/eliminar requieren ver.
                    $map[$v['key'] . '|' . $cap] = $cap === 'ver' ? $base : ($base && $verB);
                }
            }
            $out[$role->value] = $map;
        }

        return $out;
    }

    /**
     * Actualiza el correo del usuario en sesión, con la contraseña actual como el cambio de contraseña: el correo
     * recibe el restablecimiento de contraseña, así que cambiarlo con una sesión ajena abierta era quedarse con la
     * cuenta (revisión del 23-nov, hallazgo 3). En el demo público la ruta ya da 403 antes
     * (DemoPublicoBloqueaConfiguracion).
     */
    public function updateProfile(Request $request)
    {
        $user = $request->user();
        // Cuenta del directorio LDAP: su correo lo vuelve a escribir el directorio en cada acceso (docs/LDAP.md) y su
        // contraseña local es aleatoria.
        if ($user->isDirectoryAccount()) {
            return back()->withErrors(['email' => 'Tu correo es el del directorio de la institución y se cambia allá.']);
        }
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'current_password' => ['required', 'current_password'],
        ], [
            'current_password.required' => 'Escribe tu contraseña actual para cambiar el correo.',
            'current_password.current_password' => 'La contraseña actual no es correcta.',
        ]);

        $user->update(['email' => $data['email']]);

        return back()->with('success', 'Correo actualizado.');
    }

    /** Mi cuenta › Firma digitalizada (MF-01): el médico sube o reemplaza su propia firma. */
    public function updateSignature(Request $request)
    {
        abort_unless($request->user()->can('aprobar-interpretacion'), 403);
        $request->validate(['signature' => ['required', ...array_slice(UserSignature::rules(), 1)]], UserSignature::messages() + [
            'signature.required' => 'Elige la imagen de tu firma.',
        ]);
        UserSignature::store($request->user(), $request->file('signature'), $request);

        return back()->with('success', 'Firma digitalizada actualizada.');
    }

    /** Mi cuenta › quitar la firma propia (no borra el archivo). */
    public function destroySignature(Request $request)
    {
        abort_unless($request->user()->can('aprobar-interpretacion'), 403);
        UserSignature::remove($request->user(), $request);

        return back()->with('success', 'Firma digitalizada retirada.');
    }

    /**
     * Imagen de la firma para la vista previa (MF-01). Solo la ve su dueño o quien administra
     * cuentas; nunca se publica en el disco público. Sin caché en el navegador.
     */
    public function showSignature(Request $request, int $id)
    {
        $user = User::findOrFail($id);
        abort_unless($request->user()->id === $user->id || $request->user()->can('gestionar-usuarios'), 403);
        $disk = UserSignature::disk($user);
        abort_unless($disk, 404);

        return Storage::disk($disk)->response($user->signature_path, null, [
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Cambio de contraseña con verificación de la actual. */
    public function updatePassword(Request $request)
    {
        $user = $request->user();
        // Cuenta del directorio LDAP: su contraseña vive en el directorio (docs/LDAP.md).
        if ($user->isDirectoryAccount()) {
            return back()->withErrors(['password' => 'Tu contraseña es la del directorio de la institución y se cambia allá.']);
        }
        $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::min(8), ...\App\Domain\Access\AccessPolicy::passwordRules()],
        ], [
            'current_password.current_password' => 'La contraseña actual no es correcta.',
        ] + \App\Domain\Access\AccessPolicy::messages());

        $user->update(['password' => $request->password]);

        return back()->with('success', 'Contraseña actualizada.');
    }

    /** Región (país e idioma) — solo admin. */
    public function updateRegion(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'country' => ['required', 'string', 'size:2'],
            'language' => ['required', 'string', 'max:5'],
        ]);

        Setting::set('country', strtoupper($data['country']));
        Setting::set('language', $data['language']);

        return back()->with('success', 'Región actualizada.');
    }

    /** Configuración del sistema (feature flags) — solo admin. */
    public function updateSystem(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'worklist_enabled' => ['required', 'boolean'],
            'quirofano_enabled' => ['required', 'boolean'],
            'expediente_qx_enabled' => ['required', 'boolean'],
            'inventario_avanzado_enabled' => ['required', 'boolean'],
            'residente_ia_enabled' => ['required', 'boolean'],
        ]);

        if (! in_array('menu.dicom', Terms::hiddenViews(), true)) {
            Setting::set('worklist_enabled', $data['worklist_enabled']);
        }
        Setting::set('residente_ia_enabled', $data['residente_ia_enabled']);
        // Módulos quirúrgicos: solo se cambian si sus interruptores están visibles; ocultos, una
        // petición armada a mano no puede encenderlos.
        if (SurgicalModules::settingsVisible()) {
            Setting::set('quirofano_enabled', $data['quirofano_enabled']);
            Setting::set('expediente_qx_enabled', $data['expediente_qx_enabled']);
            Setting::set('inventario_avanzado_enabled', $data['inventario_avanzado_enabled']);
        }

        return back()->with('success', 'Configuración del sistema actualizada.');
    }

    /**
     * Modo demostración vs. base en vivo — solo admin, con confirmación escrita.
     *  - `clinic_live`: "esta base ya tiene datos reales". Encendida bloquea las cuentas demo (sin
     *    borrarlas), quita los accesos rápidos y frena los seeders de demostración. Encenderla exige
     *    escribir CONFIRMO y un administrador propio (no demo) activo, para no dejar el sistema sin
     *    quién entre. Es de UN SOLO SENTIDO desde la pantalla: volver a demostración reactivaría
     *    cuentas con acceso rápido sobre datos reales; eso solo se
     *    hace por consola con `php artisan exclierad:volver-a-demo`.
     *  - `demo_quick_access_enabled`: muestra u oculta los accesos rápidos del login.
     * Todo cambio queda en audit_log.
     */
    public function updateDemo(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'clinic_live' => ['required', 'boolean'],
            'quick_access_enabled' => ['required', 'boolean'],
            'confirmation' => ['nullable', 'string', 'max:20'],
        ]);

        $wasLive = DemoAccess::clinicLive();
        $wasQuick = (bool) Setting::get(DemoAccess::QUICK_ACCESS, true);
        $live = (bool) $data['clinic_live'];

        if ($wasLive && ! $live) {
            return back()->withErrors(['clinic_live' => 'Una base en vivo no vuelve a demostración desde la pantalla: reactivaría los accesos rápidos sobre datos reales. Lo hace sistemas por consola.']);
        }

        if ($live !== $wasLive) {
            if (mb_strtoupper(trim((string) ($data['confirmation'] ?? ''))) !== 'CONFIRMO') {
                return back()->withErrors(['confirmation' => 'Escribe CONFIRMO para cambiar el estado de la base.']);
            }
            $hasRealAdmin = User::where('role', UserRole::ADMIN)->where('active', true)->where('is_demo', false)->exists();
            if ($live && ! $hasRealAdmin) {
                return back()->withErrors(['clinic_live' => 'Antes de declarar la base en vivo crea un administrador propio (no demo): las cuentas de demostración dejarán de entrar.']);
            }
        }

        Setting::set(DemoAccess::CLINIC_LIVE, $live);
        Setting::set(DemoAccess::QUICK_ACCESS, (bool) $data['quick_access_enabled']);

        \App\Models\AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'SETTINGS_DEMO_MODE',
            'description' => $live !== $wasLive
                ? ($live ? 'Base declarada EN VIVO: cuentas demo bloqueadas.' : 'Base devuelta a modo DEMOSTRACIÓN: cuentas demo habilitadas.')
                : 'Accesos rápidos de demostración '.($data['quick_access_enabled'] ? 'encendidos.' : 'apagados.'),
            'old_values' => ['clinic_live' => $wasLive, 'demo_quick_access_enabled' => $wasQuick],
            'new_values' => ['clinic_live' => $live, 'demo_quick_access_enabled' => (bool) $data['quick_access_enabled']],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', $live ? 'La base está en vivo: las cuentas de demostración quedaron bloqueadas.' : 'Modo demostración actualizado.');
    }

    /**
     * Biopsias: enciende o apaga el módulo — solo admin. Endpoint propio (no updateSystem) para que
     * su bandera, encendida por defecto, no dependa del formulario de los demás módulos.
     */
    public function updateBiopsias(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate(['biopsias_enabled' => ['required', 'boolean']]);

        Setting::set('biopsias_enabled', (bool) $data['biopsias_enabled']);

        return back()->with('success', 'Módulo de Biopsias '.($data['biopsias_enabled'] ? 'activado.' : 'desactivado.'));
    }

    /**
     * Ilustración para paciente en mastografía: enciende o apaga la función — solo admin. Endpoint
     * propio (como Biopsias) para que su bandera, encendida por omisión, no dependa del formulario de
     * los demás módulos. El cambio queda en audit_log.
     */
    public function updateIlustracion(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate(['ilustracion_enabled' => ['required', 'boolean']]);

        $flag = \App\Http\Middleware\EnsureIlustracionEnabled::FLAG;
        $was = \App\Http\Middleware\EnsureIlustracionEnabled::enabled();
        $now = (bool) $data['ilustracion_enabled'];
        Setting::set($flag, $now);

        \App\Models\AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'SETTINGS_ILUSTRACION',
            'description' => 'Ilustración para paciente (mastografía) '.($now ? 'activada.' : 'desactivada.'),
            'old_values' => [$flag => $was],
            'new_values' => [$flag => $now],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', 'Ilustración para paciente '.($now ? 'activada.' : 'desactivada.'));
    }

    /** Perfil de la App Procedimientos (qué tabs se muestran) — solo admin. */
    public function updateProcedures(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'proc_radiologia' => ['required', 'boolean'],
            'proc_hospitalario' => ['required', 'boolean'],
        ]);

        Setting::set('proc_radiologia', $data['proc_radiologia']);
        Setting::set('proc_hospitalario', $data['proc_hospitalario']);

        return back()->with('success', 'Configuración de App Procedimientos actualizada.');
    }

    /** Datos de la empresa (unidad médica) — solo admin. */
    public function updateCompany(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'rfc' => ['nullable', 'string', 'max:13'],
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
        ]);

        Setting::set('company_name', $data['name']);
        Setting::set('company_rfc', $data['rfc'] ?? '');
        Setting::set('company_address', $data['address'] ?? '');
        Setting::set('company_phone', $data['phone'] ?? '');

        if ($request->hasFile('logo')) {
            Setting::set('company_logo_path', $request->file('logo')->store('company', 'public'));
        }

        return back()->with('success', 'Datos de la empresa actualizados.');
    }

    /** Alta/edición de usuario — solo admin (movido de Catálogos). */
    public function storeUser(Request $request)
    {
        $this->authorizeAdmin($request);
        $request->validate([
            'id' => 'nullable|exists:users,id',
            'name' => 'required|string|max:255',
            ...$this->accountRules($request),
            'password' => $this->accountPasswordRules($request),
            'role' => ['required', Rule::enum(UserRole::class)],
            'branch_id' => 'nullable|exists:branches,id',
            'show_kpis' => 'required|boolean',
            'active' => 'required|boolean',
            'professional_id' => 'nullable|string|max:50',
            'specialty' => 'nullable|string|max:120',
            'specialty_professional_id' => 'nullable|string|max:50',
            'signature' => UserSignature::rules(),
            'remove_signature' => 'nullable|boolean',
            'payer_id' => ['nullable', 'exists:payers,id', Rule::requiredIf((int) $request->role === UserRole::DEPENDENCIA->value)],
            'doctor_id' => ['nullable', 'exists:doctors,id', Rule::requiredIf((int) $request->role === UserRole::DOCTOR->value)],
        ], $this->accountMessages() + UserSignature::messages() + [
            'payer_id.required' => 'La cuenta Dependencia necesita su convenio: solo verá los estudios de ese convenio.',
            'doctor_id.required' => 'La cuenta Médico referente necesita su ficha de médico: solo verá los estudios que envió.',
        ]);

        // Para la bitácora de cambios de rol y de correo (29-nov-2026, H3).
        $existente = $request->id ? User::find($request->id) : null;
        $antes = $existente ? ['role' => $existente->role?->value, 'email' => $existente->email] : null;

        DB::transaction(function () use ($request, $antes) {
            $data = [
                'name' => $request->name,
                'username' => $request->filled('username') ? trim($request->username) : null,
                'email' => $request->filled('email') ? trim($request->email) : null,
                'role' => $request->role,
                'branch_id' => $request->branch_id,
                'show_kpis' => $request->show_kpis,
                'active' => $request->active,
                'professional_id' => $request->professional_id,
                'specialty' => $request->specialty,
                'specialty_professional_id' => $request->specialty_professional_id,
                // MF-04: solo la Dependencia lleva convenio.
                'payer_id' => (int) $request->role === UserRole::DEPENDENCIA->value ? $request->payer_id : null,
                // MF-03: solo el Médico referente lleva ficha de médico que envía.
                'doctor_id' => (int) $request->role === UserRole::DOCTOR->value ? $request->doctor_id : null,
            ];
            if ($request->filled('password')) {
                $data['password'] = Hash::make($request->password);
            }
            if (! $request->id) {
                do {
                    $pin = str_pad((string) rand(0, 9999), 4, '0', STR_PAD_LEFT);
                } while (User::where('pin', $pin)->exists());
                $data['pin'] = $pin;
            }
            $user = User::updateOrCreate(['id' => $request->id], $data);
            // Firma digitalizada (MF-01): disco privado; quitarla solo limpia la columna.
            if ($request->hasFile('signature')) {
                UserSignature::store($user, $request->file('signature'), $request);
            } elseif ($request->boolean('remove_signature')) {
                UserSignature::remove($user, $request);
            }
            // Contraseña temporal a una cuenta existente (p. ej. sin correo para restablecerla).
            if ($request->id && $request->filled('password')) {
                $this->auditPasswordSetByAdmin($request, $user);
            }
            $this->auditRoleOrEmailChange($request, $user, $antes);
        });

        return back()->with('success', 'Usuario guardado exitosamente.');
    }

    /** Guarda los OVERRIDES de vistas de un usuario (3 estados por vista). */
    public function saveUserPermissions(Request $request, int $userId)
    {
        $this->authorizeAdmin($request);
        $user = User::findOrFail($userId);

        // overrides: { view_key: 'inherit' | 'on' | 'off' }
        $data = $request->validate(['overrides' => 'present|array']);

        DB::transaction(function () use ($user, $data) {
            foreach ($data['overrides'] as $composite => $state) {
                [$key, $cap] = array_pad(explode('|', $composite, 2), 2, 'ver');
                if (! ViewRegistry::exists($key) || ! in_array($cap, ViewRegistry::capsFor($key), true)) {
                    continue;
                }
                if ($state === 'inherit') {
                    UserViewOverride::where('user_id', $user->id)->where('view_key', $key)->where('capability', $cap)->delete();
                } elseif (in_array($state, ['on', 'off'], true)) {
                    UserViewOverride::updateOrCreate(
                        ['user_id' => $user->id, 'view_key' => $key, 'capability' => $cap],
                        ['enabled' => $state === 'on'],
                    );
                }
            }
        });

        // Matriz 2, renglón 67: el cambio de permisos queda en bitácora.
        \App\Models\AuditLog::create([
            'user_id' => $request->user()->id, 'action' => 'USER_PERMISSIONS_UPDATED', 'model_type' => User::class, 'model_id' => $user->id,
            'description' => "Permisos de {$user->name} actualizados.", 'new_values' => ['overrides' => $data['overrides']],
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', "Permisos de {$user->name} actualizados.");
    }

    /** Guarda la PLANTILLA de vistas de un rol (default que heredan sus usuarios). */
    public function saveRolePermissions(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'role' => 'required|integer',
            'settings' => 'present|array', // { view_key: 'default' | 'on' | 'off' }
        ]);

        DB::transaction(function () use ($data) {
            foreach ($data['settings'] as $composite => $state) {
                [$key, $cap] = array_pad(explode('|', $composite, 2), 2, 'ver');
                if (! ViewRegistry::exists($key) || ! in_array($cap, ViewRegistry::capsFor($key), true)) {
                    continue;
                }
                if ($state === 'default') {
                    RoleViewSetting::where('role', $data['role'])->where('view_key', $key)->where('capability', $cap)->delete();
                } elseif (in_array($state, ['on', 'off'], true)) {
                    RoleViewSetting::updateOrCreate(
                        ['role' => $data['role'], 'view_key' => $key, 'capability' => $cap],
                        ['enabled' => $state === 'on'],
                    );
                }
            }
        });

        // Matriz 2, renglón 67: el cambio de la plantilla del grupo (rol) queda en bitácora.
        \App\Models\AuditLog::create([
            'user_id' => $request->user()->id, 'action' => 'ROLE_PERMISSIONS_UPDATED',
            'description' => 'Plantilla de permisos del rol '.(UserRole::tryFrom((int) $data['role'])?->label() ?? $data['role']).' actualizada.',
            'new_values' => ['role' => (int) $data['role'], 'settings' => $data['settings']],
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', 'Plantilla del rol actualizada.');
    }

    private function authorizeAdmin(Request $request): void
    {
        $role = $request->user()->role;
        abort_unless(($role?->value ?? $role) === 1, 403);
    }
}

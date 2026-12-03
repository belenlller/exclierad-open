<?php

namespace App\Http\Controllers;

use App\Models\StudyType;
use App\Models\Payer;
use App\Models\User;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Modality;
use App\Models\Anesthesiologist;
use App\Models\Equipment;
use App\Models\Nurse;
use App\Models\OperatingRoom;
use App\Models\PriceList;
use App\Models\Surgeon;
use App\Enums\UserRole;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CatalogController extends Controller
{
    use Concerns\ManagesUserAccounts;

    /**
     * Display listings of all catalogs.
     */
    public function index(Request $request): Response|\Illuminate\Http\RedirectResponse
    {
        // Las cuentas viven en Configuración › Usuarios (MF-01): /u ya no abre una pestaña vacía.
        if ($request->path() === 'u' && $request->user()->can('es-admin')) {
            return redirect()->route('settings.index', ['tab' => 'usuarios']);
        }
        // Acceso por gate de pantalla (matriz 2026-06-18): Admin + Administrativo + Capturista.
        // Antes estaba forzado a ADMIN, lo que bloqueaba a Administrativo aunque la ruta lo permitía.
        abort_unless(Auth::user()->can('gestionar-catalogos'), 403);

        $studyTypes = StudyType::with(['modality', 'prices', 'materials:id,name'])->orderBy('name')->get();
        // Catálogo de insumos para el editor de BOM (material necesario por servicio).
        $materials = \App\Models\Material::where('active', true)->orderBy('name')->get(['id', 'name']);
        $payers = Payer::orderBy('name')->get();
        // Solo lo que usa la pantalla (vincular personal quirúrgico a una cuenta): las cuentas se administran en
        // Configuración › Usuarios. Antes iba el usuario completo (correo y PIN) a la Capturista y al Administrativo.
        $users = User::orderBy('name')->get(['id', 'name', 'professional_id']);
        $modalities = Modality::all();
        $branches = Branch::ordered()->with('hours:id,branch_id,weekday,opens_at,closes_at')->get()
            // Lista de servicios de cada unidad (solo cuenta si tiene catálogo restringido).
            ->each(fn (Branch $b) => $b->setAttribute('study_type_ids', $b->studyTypes()->pluck('study_types.id')->map(fn ($id) => (int) $id)->all())
                // Aviso en Catálogos: datos sanitarios que faltan (el PDF usa los de la marca mientras tanto).
                ->setAttribute('missing_sanitary', $b->missingSanitaryFields()));
        // Scoping por unidad: servicios/convenios/insumos son catálogo GLOBAL; equipos, quirófanos
        // y personal quirúrgico son recursos POR UNIDAD → casados a la unidad del usuario si no ve todas.
        $branchId = $request->user()->scopedBranch($request->input('branch_id'));
        // Equipos/salas (recursos de la agenda): se administran aquí en Catálogos.
        $equipment = Equipment::with(['branch:id,name', 'modality:id,name,code'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('sort_order')->orderBy('name')->get();
        // Quirófanos (recursos de la AgendaQX) — solo si el módulo está activo.
        $quirofanoEnabled = (bool) \App\Models\Setting::get('quirofano_enabled', false);
        $operatingRooms = $quirofanoEnabled
            ? OperatingRoom::with('branch:id,name')->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->orderBy('sort_order')->orderBy('name')->get()
            : collect();
        // Personal quirúrgico (catálogos separados) — solo si el módulo está activo. branch_id nullable
        // (personal sin unidad = compartido): se muestra el de la unidad + los sin unidad.
        $staffScope = fn ($q) => $branchId ? $q->where(fn ($w) => $w->where('branch_id', $branchId)->orWhereNull('branch_id')) : $q;
        $surgeons = $quirofanoEnabled ? $staffScope(Surgeon::with('branch:id,name', 'user:id,name'))->orderBy('name')->get() : collect();
        $anesthesiologists = $quirofanoEnabled ? $staffScope(Anesthesiologist::with('branch:id,name', 'user:id,name'))->orderBy('name')->get() : collect();
        $nurses = $quirofanoEnabled ? $staffScope(Nurse::with('branch:id,name', 'user:id,name'))->orderBy('name')->get() : collect();

        // Let's structure pricing map: [study_type_id][payer_id] = price
        $pricesMap = [];
        $prices = PriceList::all();
        foreach ($prices as $p) {
            $pricesMap[$p->study_type_id][$p->payer_id] = (float) $p->price;
        }

        // Determine active tab based on route path
        $path = $request->path();
        $initialTab = 'services';
        if ($path === 'dependencias') {
            $initialTab = 'payers';
        }

        return Inertia::render('Catalogs', [
            'studyTypes' => $studyTypes,
            'materials' => $materials,
            'payers' => $payers,
            'users' => $users,
            'modalities' => $modalities,
            'branches' => $branches,
            // Módulos que se encienden o apagan por unidad (Catálogos → Unidades).
            'branchModules' => \App\Enums\BranchModule::options(),
            'equipment' => $equipment,
            'operatingRooms' => $operatingRooms,
            'surgeons' => $surgeons,
            'anesthesiologists' => $anesthesiologists,
            'nurses' => $nurses,
            'quirofanoEnabled' => $quirofanoEnabled,
            'pricesMap' => $pricesMap,
            // Caja (feat/caja): formas de pago (solo renombrar u ocultar).
            'paymentMethods' => app(\App\Domain\Billing\PaymentMethodCatalog::class)->adminList(),
            'initialTab' => $initialTab,
            // PA-04: el alta solo ofrece los roles que quien actúa puede asignar (los demás, para leer).
            'roles' => collect(UserRole::cases())->map(fn($role) => [
                'value' => $role->value,
                'label' => $role->label(),
                // H3 (29-nov-2026): salvo el Administrador, solo rangos MENORES al propio.
                'assignable' => $request->user()->role === UserRole::ADMIN
                    || ($role !== UserRole::ADMIN && $role->rank() < $request->user()->role->rank()),
            ]),
            // Flash de sesión: Catalogs.vue ya esperaba estas props pero no se enviaban.
            'successMessage' => session('success'),
            'errorMessage' => session('error'),
        ]);
    }

    /**
     * Store or update a service (study type) and its prices.
     */
    public function storeService(Request $request)
    {
        $request->validate([
            'id' => 'nullable|exists:study_types,id',
            'name' => 'required|string|max:255',
            'modality_id' => 'required|exists:modalities,id',
            'is_interpretable' => 'required|boolean',
            // Biopsias: procedimiento intervencionista (abre un caso). Opcional para no romper clientes viejos.
            'is_interventional' => 'sometimes|boolean',
            'active' => 'required|boolean',
            'prices' => 'nullable|array', // Format: [payer_id => price_value]
            // BOM de insumos (paridad con el sistema anterior): [{material_id, quantity}]
            'materials' => 'nullable|array',
            'materials.*.material_id' => 'required|exists:materials,id',
            'materials.*.quantity' => 'required|numeric|min:0.01',
            // Caja (feat/caja): % de puntos de cliente frecuente del servicio (0 = no da puntos).
            'points_percent' => 'nullable|numeric|min:0|max:100',
            // Agenda: duración típica para proponer el fin de la cita (vacío = 30 min).
            'duration_minutes' => 'nullable|integer|min:5|max:720',
        ]);

        DB::transaction(function () use ($request) {
            $studyType = StudyType::updateOrCreate(
                ['id' => $request->id],
                [
                    'name' => $request->name,
                    'modality_id' => $request->modality_id,
                    'is_interpretable' => $request->is_interpretable,
                    'active' => $request->active,
                    // Biopsias: solo si el formulario lo manda (si no, conserva el valor actual).
                    ...($request->has('is_interventional') ? ['is_interventional' => $request->boolean('is_interventional')] : []),
                    // Caja (feat/caja): % de puntos de cliente frecuente, solo si el formulario lo manda.
                    ...($request->filled('points_percent') ? ['points_percent' => (float) $request->points_percent] : []),
                    // Agenda: solo si el formulario lo manda (vacío la borra → 30 min por omisión).
                    ...($request->has('duration_minutes') ? ['duration_minutes' => $request->filled('duration_minutes') ? (int) $request->duration_minutes : null] : []),
                ]
            );

            if ($request->has('prices')) {
                foreach ($request->prices as $payerId => $priceValue) {
                    if ($priceValue !== null && $priceValue !== '') {
                        PriceList::updateOrCreate(
                            [
                                'study_type_id' => $studyType->id,
                                'payer_id' => $payerId,
                            ],
                            [
                                'price' => (float) $priceValue,
                            ]
                        );
                    }
                }
            }

            // Sincronizar el BOM de insumos del servicio.
            if ($request->has('materials')) {
                $sync = collect($request->materials)
                    ->mapWithKeys(fn ($m) => [(int) $m['material_id'] => ['quantity' => (float) $m['quantity']]]);
                $studyType->materials()->sync($sync);
            }
        });

        return redirect()->back()->with('success', 'Servicio guardado exitosamente.');
    }

    /**
     * Store or update a payer.
     */
    public function storePayer(Request $request)
    {
        $request->validate([
            'id' => 'nullable|exists:payers,id',
            'name' => 'required|string|max:255',
            'active' => 'required|boolean',
        ]);

        Payer::updateOrCreate(
            ['id' => $request->id],
            [
                'name' => $request->name,
                'active' => $request->active,
            ]
        );

        return redirect()->back()->with('success', 'Dependencia guardada exitosamente.');
    }

    /**
     * Store a new user or update an existing one.
     */
    public function storeUser(Request $request)
    {
        // BX-22: las cuentas (alta, rol, PIN) son de Admin y Administrativo; el Capturista no.
        abort_unless(Gate::allows('gestionar-usuarios'), 403);
        $request->validate([
            'id' => 'nullable|exists:users,id',
            'name' => 'required|string|max:255',
            ...$this->accountRules($request),
            'password' => $this->accountPasswordRules($request),
            'role' => ['required', Rule::enum(UserRole::class)],
            'branch_id' => 'nullable|exists:branches,id',
            'show_kpis' => 'required|boolean',
            'active' => 'required|boolean',
            // Cédula profesional y firma digitalizada del médico (se estampan en el PDF de resultados)
            'professional_id' => 'nullable|string|max:50',
            'specialty' => 'nullable|string|max:120',
            'specialty_professional_id' => 'nullable|string|max:50',
            'signature' => \App\Support\UserSignature::rules(),
            'remove_signature' => 'nullable|boolean',
            'payer_id' => ['nullable', 'exists:payers,id', Rule::requiredIf((int) $request->role === UserRole::DEPENDENCIA->value)],
            'doctor_id' => ['nullable', 'exists:doctors,id', Rule::requiredIf((int) $request->role === UserRole::DOCTOR->value)],
        ], $this->accountMessages() + \App\Support\UserSignature::messages() + [
            'payer_id.required' => 'La cuenta Dependencia necesita su convenio: solo verá los estudios de ese convenio.',
            'doctor_id.required' => 'La cuenta Médico referente necesita su ficha de médico: solo verá los estudios que envió.',
        ]);

        // PA-04: nadie asigna un rol superior al suyo ni toca una cuenta de rango mayor (ADMIN solo otro ADMIN).
        $this->authorizeRoleChange($request, $request->id ? User::find($request->id) : null, UserRole::from((int) $request->role));

        // Poner contraseña a una cuenta que ya existe es cosa del Administrador (queda en audit_log).
        abort_if($request->id && $request->filled('password') && Gate::denies('es-admin'), 403,
            'Solo un administrador asigna contraseñas a cuentas existentes.');

        // Rol y correo entre cuentas del mismo rango (28 y 29-nov-2026, H3). PA-04 admite el mismo rango y la
        // regla del correo se saltaba en dos peticiones (bajar el rol del otro, cambiarle el correo, devolverle el
        // rol) para restablecerle la contraseña y quedarse con su cuenta. Salvo el Administrador:
        //  - nadie asigna un rango igual o mayor al propio (bajarse uno mismo sí);
        //  - nadie cambia el rol ni el correo de OTRA cuenta cuyo rango ACTUAL es igual o mayor al suyo.
        $actor = $request->user();
        $target = $request->id ? User::find($request->id) : null;
        $pedido = UserRole::from((int) $request->role);
        $nuevoCorreo = $request->filled('email') ? trim((string) $request->email) : null;
        $cambiaRol = ! $target || $target->role !== $pedido;
        $cambiaCorreo = $target && mb_strtolower((string) $nuevoCorreo) !== mb_strtolower((string) $target->email);
        if (Gate::denies('es-admin')) {
            abort_if($cambiaRol && $pedido->rank() >= $actor->role->rank(), 403,
                'No puedes asignar un rol igual o superior al tuyo.');
            if ($target && $target->id !== $actor->id && $target->role && $target->role->rank() >= $actor->role->rank()) {
                abort_if($cambiaRol || $cambiaCorreo, 403,
                    'Solo un administrador cambia el rol o el correo de una cuenta de tu mismo rango o superior.');
            }
        }
        $antes = $target ? ['role' => $target->role?->value, 'email' => $target->email] : null;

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

            if (!$request->id) {
                // Generate a unique 4-digit PIN for new user
                do {
                    $pin = str_pad(rand(0, 9999), 4, '0', STR_PAD_LEFT);
                } while (User::where('pin', $pin)->exists());
                $data['pin'] = $pin;
            }

            $user = User::updateOrCreate(
                ['id' => $request->id],
                $data
            );
            if ($request->id && $request->filled('password')) {
                $this->auditPasswordSetByAdmin($request, $user);
            }
            $this->auditRoleOrEmailChange($request, $user, $antes);
            // Firma digitalizada (MF-01): disco privado, igual que en Configuración › Usuarios.
            if ($request->hasFile('signature')) {
                \App\Support\UserSignature::store($user, $request->file('signature'), $request);
            } elseif ($request->boolean('remove_signature')) {
                \App\Support\UserSignature::remove($user, $request);
            }
        });

        return redirect()->back()->with('success', 'Usuario guardado exitosamente.');
    }

    /**
     * Update a user's PIN code.
     */
    public function updatePin(Request $request, $id)
    {
        abort_unless(Gate::allows('gestionar-usuarios'), 403);
        $request->validate([
            'pin' => 'required|string|size:4',
        ]);

        $pin = $request->pin;
        $actor = $request->user();

        // Primero quién puede tocar ESTE PIN, y solo después si el PIN está libre: antes la respuesta de
        // «repetido» salía sin revisar permisos.
        $user = User::findOrFail($id);
        $this->authorizeRoleChange($request, $user, null);
        // PIN de cuentas del mismo rango (segunda revisión, 29-nov-2026). Con el PIN de otro Administrativo
        // se autorizan cancelaciones a su nombre. Misma regla que el rol y el correo: salvo el Administrador,
        // nadie cambia el PIN de OTRA cuenta cuyo rango es igual o mayor al suyo; el propio, sí.
        if (Gate::denies('es-admin') && $user->id !== $actor->id && $user->role && $user->role->rank() >= $actor->role->rank()) {
            abort(403, 'Solo un administrador cambia el PIN de una cuenta de tu mismo rango o superior.');
        }

        // Límite de intentos por quien actúa: el aviso de PIN ocupado no debe servir para ir probando cuáles
        // existen. Diez cambios por hora y tres PIN ocupados por hora; pasado eso, a esperar.
        $llaveIntentos = 'pin-cambio:'.$actor->id;
        $llaveOcupados = 'pin-ocupado:'.$actor->id;
        if (RateLimiter::tooManyAttempts($llaveIntentos, 10) || RateLimiter::tooManyAttempts($llaveOcupados, 3)) {
            return redirect()->back()->withErrors(['pin' => 'Demasiados intentos de cambiar PIN. Intente de nuevo más tarde.']);
        }
        RateLimiter::hit($llaveIntentos, 3600);

        // El PIN debe ser único, pero el mensaje no dice si otro usuario ya lo tiene.
        if (User::where('pin', $pin)->where('id', '!=', $id)->exists()) {
            RateLimiter::hit($llaveOcupados, 3600);

            return redirect()->back()->withErrors(['pin' => 'No se pudo asignar ese PIN. Elija otro.']);
        }

        $user->update(['pin' => $pin]);

        return redirect()->back()->with('success', 'PIN actualizado correctamente.');
    }

    /**
     * PA-04: quien actúa no asigna un rol que no le corresponde ni modifica una cuenta de rango
     * superior al suyo (así un Administrativo no cambia el correo o el PIN de un Admin, ni se asciende).
     */
    private function authorizeRoleChange(Request $request, ?User $target, ?UserRole $requested): void
    {
        $actor = $request->user()->role;
        abort_if($target && ! $target->role?->assignableBy($actor), 403, 'No puedes modificar una cuenta con un rol superior al tuyo.');
        abort_if($requested && ! $requested->assignableBy($actor), 403, 'No puedes asignar un rol superior al tuyo.');
    }

    /**
     * Store or update an equipment/room (agenda resource).
     */
    public function storeEquipment(Request $request)
    {
        $request->validate([
            'id' => 'nullable|exists:equipment,id',
            'name' => 'required|string|max:255',
            'code' => 'nullable|string|max:50',
            'modality_id' => 'nullable|exists:modalities,id',
            'branch_id' => 'required|exists:branches,id',
            'capacity' => 'nullable|integer|min:1',
            'active' => 'required|boolean',
        ]);

        Equipment::updateOrCreate(
            ['id' => $request->id],
            [
                'name' => $request->name,
                'code' => $request->code,
                'modality_id' => $request->modality_id,
                'branch_id' => $request->branch_id,
                'capacity' => $request->capacity ?? 1,
                'active' => $request->active,
            ]
        );

        return redirect()->back()->with('success', 'Equipo / sala guardado exitosamente.');
    }

    /**
     * Store or update a branch ("Unidad": sucursal física o departamento interno).
     */
    public function storeBranch(Request $request)
    {
        // La clave se guarda en mayúsculas: se normaliza antes de validar que no se repita.
        $request->merge(['code' => $request->filled('code') ? strtoupper(trim((string) $request->input('code'))) : null]);
        $data = $request->validate([
            'id' => 'nullable|exists:branches,id',
            'code' => ['nullable', 'string', 'max:8', 'regex:/^[A-Za-z0-9]+$/', Rule::unique('branches', 'code')->ignore($request->id)],
            'name' => 'required|string|max:255',
            'short_name' => 'nullable|string|max:40',
            'address' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:60',
            'whatsapp' => ['nullable', 'string', 'max:20', 'regex:/^\d{10,15}$/'],
            'schedule_text' => 'nullable|string|max:120',
            // Logotipo publicado con el despliegue (public/brands/...): solo rutas relativas, sin «..».
            'logo_path' => ['nullable', 'string', 'max:255', 'regex:/^brands\/[A-Za-z0-9_\/.-]+\.(svg|png|jpg|jpeg|webp)$/', 'not_regex:/\.\./'],
            'is_main' => 'boolean',
            'active' => 'boolean',
            'sort_order' => 'nullable|integer|min:0|max:65535',
            // Horario de atención: una fila por día que abre (sin filas = sin validar horario).
            'hours' => 'sometimes|array|max:7',
            'hours.*.weekday' => 'required|integer|between:1,7|distinct',
            'hours.*.opens_at' => 'required|date_format:H:i',
            'hours.*.closes_at' => 'required|date_format:H:i',
            // Procedimientos por unidad: con catálogo restringido solo se ofrece lo de la lista.
            'catalog_restricted' => 'boolean',
            'study_type_ids' => 'sometimes|array',
            'study_type_ids.*' => 'integer|distinct|exists:study_types,id',
            // Módulos de la unidad (vacío o ausente = sin cambio; todos = NULL, incluye los futuros).
            'modules' => 'sometimes|nullable|array|min:1',
            'modules.*' => ['string', 'distinct', Rule::enum(\App\Enums\BranchModule::class)],
            // Códigos de sede del AccessionNumber (ligado PACS), separados por coma.
            'pacs_codes' => ['nullable', 'string', 'max:60', 'regex:/^\s*[A-Za-z]{2,8}(\s*,\s*[A-Za-z]{2,8})*\s*$/'],
            // Datos sanitarios de la sede (PDF de interpretación y carta al médico).
            'sanitary_license_kind' => 'nullable|in:licencia,aviso',
            'sanitary_license' => 'nullable|string|max:120',
            'sanitary_responsible' => 'nullable|string|max:160',
            'sanitary_responsible_specialty' => 'nullable|string|max:120',
            'sanitary_responsible_license' => ['nullable', 'string', 'max:30', 'regex:/^[0-9A-Za-z-]+$/'],
            'sanitary_responsible_specialty_license' => ['nullable', 'string', 'max:30', 'regex:/^[0-9A-Za-z-]+$/'],
        ], [
            'whatsapp.regex' => 'El WhatsApp va solo con dígitos, con lada de país (ej. 526141234567).',
            'logo_path.regex' => 'El logotipo debe ser una ruta dentro de brands/ (svg, png, jpg o webp).',
            'logo_path.not_regex' => 'El logotipo debe ser una ruta dentro de brands/ (svg, png, jpg o webp).',
            'modules.min' => 'Enciende al menos un módulo.',
            'pacs_codes.regex' => 'Códigos de 2 a 8 letras separados por coma (ej. ABC, DEF).',
            'sanitary_responsible_license.regex' => 'La cédula va sin espacios (números y letras).',
            'sanitary_responsible_specialty_license.regex' => 'La cédula va sin espacios (números y letras).',
        ]);

        foreach ($data['hours'] ?? [] as $i => $h) {
            if ($h['closes_at'] <= $h['opens_at']) {
                return redirect()->back()->withErrors(["hours.{$i}.closes_at" => 'El cierre tiene que ser después de la apertura.']);
            }
        }
        // Un código de sede es de una sola unidad (si no, el ligado no sabría a cuál mandar el estudio).
        if (array_key_exists('pacs_codes', $data)) {
            $codes = Branch::splitCodes($data['pacs_codes'] ?? null);
            $taken = Branch::whereNotNull('pacs_codes')->when($request->id, fn ($q) => $q->whereKeyNot($request->id))->get(['pacs_codes'])
                ->flatMap(fn ($b) => Branch::splitCodes($b->pacs_codes))->intersect($codes)->values();
            if ($taken->isNotEmpty()) {
                return redirect()->back()->withErrors(['pacs_codes' => 'Ya es de otra unidad: '.$taken->implode(', ').'.']);
            }
            $data['pacs_codes'] = $codes === [] ? null : implode(', ', $codes);
        }
        $hours = $data['hours'] ?? null;
        $studyTypeIds = $data['study_type_ids'] ?? null;
        $emptyList = $studyTypeIds === []
            || ($studyTypeIds === null && ! ($request->id && DB::table('branch_study_type')->where('branch_id', $request->id)->exists()));
        if (($data['catalog_restricted'] ?? false) && $emptyList) {
            return redirect()->back()->withErrors(['study_type_ids' => 'Una unidad con catálogo restringido necesita al menos un servicio.']);
        }
        $fields = collect($data)->except(['id', 'hours', 'study_type_ids'])->all();
        // Todos los módulos marcados = NULL (la unidad recibe también los módulos que se agreguen después).
        if (array_key_exists('modules', $fields) && is_array($fields['modules'])
            && count(array_unique($fields['modules'])) === count(\App\Enums\BranchModule::cases())) {
            $fields['modules'] = null;
        }
        $fields['sort_order'] = $fields['sort_order'] ?? 0;

        $before = $request->id ? Branch::find($request->id)?->only(array_keys($fields)) : null;
        if ($request->id && ($before['is_main'] ?? false) && array_key_exists('is_main', $fields) && ! $fields['is_main']) {
            return redirect()->back()->withErrors(['is_main' => 'Siempre debe haber una unidad principal: marca otra como principal en su lugar.']);
        }
        if ($request->id && array_key_exists('active', $fields) && ! $fields['active'] && ($before['is_main'] ?? false)) {
            return redirect()->back()->withErrors(['active' => 'La unidad principal no se puede desactivar.']);
        }

        DB::transaction(function () use ($request, $fields, $before, $hours, $studyTypeIds) {
            // Una sola principal: marcar una desmarca las demás.
            if (! empty($fields['is_main'])) {
                Branch::where('is_main', true)->when($request->id, fn ($q) => $q->whereKeyNot($request->id))->update(['is_main' => false]);
            }
            $branch = Branch::updateOrCreate(['id' => $request->id], $fields);
            // La primera unidad de una instalación nueva es la principal.
            if (! Branch::where('is_main', true)->exists()) {
                $branch->update(['is_main' => true]);
            }
            // Horario: se reemplaza completo solo si el formulario lo manda ([] = sin horario).
            $extraLog = [];
            if ($hours !== null) {
                BranchHour::where('branch_id', $branch->id)->delete();
                foreach ($hours as $h) {
                    BranchHour::create(['branch_id' => $branch->id, 'weekday' => $h['weekday'], 'opens_at' => $h['opens_at'], 'closes_at' => $h['closes_at']]);
                }
                $extraLog = ['hours' => collect($hours)->sortBy('weekday')->values()->all()];
            }
            // Lista de servicios: se reemplaza completa solo si el formulario la manda.
            if ($studyTypeIds !== null) {
                $branch->studyTypes()->sync($studyTypeIds);
                $extraLog['study_type_ids'] = collect($studyTypeIds)->map(fn ($id) => (int) $id)->sort()->values()->all();
            }

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => $before ? 'BRANCH_UPDATE' : 'BRANCH_CREATE',
                'description' => "Unidad #{$branch->id} ({$branch->name}) ".($before ? 'actualizada' : 'creada'),
                'model_type' => Branch::class,
                'model_id' => $branch->id,
                'old_values' => $before,
                'new_values' => [...$branch->only(array_keys($fields)), ...$extraLog],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return redirect()->back()->with('success', 'Unidad guardada exitosamente.');
    }

    /**
     * Alta/edición de un quirófano (recurso de la AgendaQX). Gateado por feature.quirofano.
     */
    public function storeOperatingRoom(Request $request)
    {
        $request->validate([
            'id' => 'nullable|exists:operating_rooms,id',
            'branch_id' => 'required|exists:branches,id',
            'name' => 'required|string|max:255',
            'code' => 'nullable|string|max:50',
            'color' => 'nullable|string|max:9',
            'sort_order' => 'nullable|integer|min:0',
            'active' => 'required|boolean',
            'notes' => 'nullable|string|max:255',
        ]);

        OperatingRoom::updateOrCreate(
            ['id' => $request->id],
            [
                'branch_id' => $request->branch_id,
                'name' => $request->name,
                'code' => $request->code,
                'color' => $request->color,
                'sort_order' => $request->sort_order ?? 0,
                'active' => $request->active,
                'notes' => $request->notes,
            ]
        );

        return redirect()->back()->with('success', 'Quirófano guardado exitosamente.');
    }

    /**
     * Alta/edición de personal quirúrgico. UI/endpoint compartidos, pero a TABLAS SEPARADAS
     * según $type (cirujanos / anestesiólogos / enfermeras). Gateado por feature.quirofano.
     */
    public function storeStaff(Request $request)
    {
        $models = [
            'surgeon' => Surgeon::class,
            'anesthesiologist' => Anesthesiologist::class,
            'nurse' => Nurse::class,
        ];

        $data = $request->validate([
            'type' => ['required', 'in:surgeon,anesthesiologist,nurse'],
            'id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:255'],
            'professional_id' => ['nullable', 'string', 'max:50'],
            'specialty' => ['nullable', 'string', 'max:120'],
            'branch_id' => ['nullable', 'exists:branches,id'],
            'user_id' => ['nullable', 'exists:users,id'],
            'active' => ['required', 'boolean'],
        ]);

        $model = $models[$data['type']];

        $model::updateOrCreate(
            ['id' => $data['id'] ?? null],
            [
                'name' => $data['name'],
                'professional_id' => $data['professional_id'] ?? null,
                'specialty' => $data['specialty'] ?? null,
                'branch_id' => $data['branch_id'] ?? null,
                'user_id' => $data['user_id'] ?? null,
                'active' => $data['active'],
            ]
        );

        $labels = ['surgeon' => 'Cirujano', 'anesthesiologist' => 'Anestesiólogo', 'nurse' => 'Enfermera/o'];

        return redirect()->back()->with('success', $labels[$data['type']].' guardado exitosamente.');
    }
}

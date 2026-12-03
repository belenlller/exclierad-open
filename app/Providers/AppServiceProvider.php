<?php

namespace App\Providers;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        if (config('app.env') === 'production' || str_starts_with(config('app.url'), 'https://')) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }

        $this->defineGates();
        $this->registerPolicies();
        $this->configureRateLimiting();
        $this->forgetWorklistCatalogsOnChange();

        // El nombre de la app (layout de correos del framework, títulos de respaldo) es el del
        // producto de la marca. Solo config: nada de BD en el arranque (artisan, builds sin BD).
        $product = trim((string) config('brand.product')) ?: trim((string) config('brand.clinic_name'));
        if ($product !== '') {
            config(['app.name' => $product]);
        }
    }

    /**
     * Login (`throttle:login`, C-5 de la prueba de carga): 5 intentos por minuto por usuario e IP, y 60 por IP.
     * Toda la oficina sale a internet por una sola IP: con el `throttle:10,1` de antes, la persona número 11
     * que entraba en el mismo minuto recibía «demasiados intentos». El usuario es el campo `login` (o el
     * `email` de siempre), sin mayúsculas ni espacios, igual que lo busca AuthController.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('login', function (Request $request) {
            $login = $request->input('login') ?? $request->input('email');
            $login = Str::lower(trim(is_string($login) ? $login : ''));

            return [
                Limit::perMinute(5)->by($login.'|'.$request->ip()),
                Limit::perMinute(60)->by($request->ip()),
            ];
        });
    }

    /**
     * Los catálogos memorizados de la lista de trabajo (C-1, App\Support\WorklistCatalogs) se olvidan en
     * cuanto alguien edita un servicio, un médico, un precio o una unidad (su lista de servicios y si el
     * catálogo es restringido), para que la pantalla no muestre datos viejos.
     */
    private function forgetWorklistCatalogsOnChange(): void
    {
        $models = [\App\Models\StudyType::class, \App\Models\Doctor::class, \App\Models\PriceList::class, \App\Models\Branch::class];
        foreach ($models as $model) {
            $model::saved(fn () => \App\Support\WorklistCatalogs::flush());
            $model::deleted(fn () => \App\Support\WorklistCatalogs::flush());
        }
    }

    /**
     * Policies por modelo (M-001): control a nivel de OBJETO, complemento de los
     * Gates por pantalla. Registro explícito (autodescubrimiento aparte) para que
     * la matriz de autorización sea visible en un solo lugar.
     */
    private function registerPolicies(): void
    {
        Gate::policy(\App\Models\Study::class, \App\Policies\StudyPolicy::class);
        Gate::policy(\App\Models\Payment::class, \App\Policies\PaymentPolicy::class);
        Gate::policy(\App\Models\Interpretation::class, \App\Policies\InterpretationPolicy::class);
        Gate::policy(\App\Models\UserPinnedPatient::class, \App\Policies\UserPinnedPatientPolicy::class);
        // Unificación de expedientes duplicados (feat/pacientes).
        Gate::policy(\App\Models\PatientMerge::class, \App\Policies\PatientMergePolicy::class);
        // Ilustración para paciente en mastografía: alcance por estudio (radiólogo asignado + unidad).
        Gate::policy(\App\Models\StudyIllustration::class, \App\Policies\StudyIllustrationPolicy::class);
        // Consentimientos de la pestaña genérica: alcance del estudio + perfil que puede firmar el tipo.
        Gate::policy(\App\Models\ConsentForm::class, \App\Policies\ConsentFormPolicy::class);
    }

    /**
     * Autorización por rol (C-2). El PIN NO autoriza nada — solo identifica al cobrador.
     * Fuente de verdad del rol: App\Enums\UserRole. Estos Gates se usan en rutas (middleware
     * `can:`), en controladores (`Gate::authorize`) y se exponen a la UI vía HandleInertiaRequests.
     */
    private function defineGates(): void
    {
        // Helper: ¿el rol del usuario está en la lista permitida?
        $isAny = fn (User $u, array $roles) => in_array($u->role, $roles, true);

        // Admin total.
        Gate::define('es-admin', fn (User $u) => $u->role === UserRole::ADMIN);
        // Datos sanitarios COFEPRIS de cada sede (Configuración › Empresa): los encargados de la clínica,
        // hoy el Administrador (quien tiene la configuración). El Capturista no (BX-22).
        Gate::define('gestionar-datos-sanitarios', fn (User $u) => in_array($u->role, [UserRole::ADMIN, UserRole::ADMINISTRATIVO], true));

        // --- Grupos de roles (matriz de permisos definida con el responsable del producto, 2026-06-18, ver PDF cambios) ---
        $admins = [UserRole::ADMIN, UserRole::ADMINISTRATIVO];
        $medicos = [UserRole::MEDICO, UserRole::DOCTOR_EXTERNO];
        // Capturista = solo captura (BX-22, decisión de producto, 2026-10-24): «captura los datos que el Admin le pide,
        // pero no puede editar, borrar o modificar cosas en el sistema». Ve y da de alta en los módulos
        // operativos (pacientes, agenda, lista de trabajo, catálogos, inventario); sin configuración,
        // usuarios, dinero ni dirección. La barrera dura es el middleware CapturistaSoloCaptura.
        // BX-26 (decisión de producto, 2026-10-24): conserva Catálogos e Inventarios (solo alta) y pierde Procedimientos
        // y Biopsias, también en consulta (ver-interpretaciones, consultar-interpretaciones, ver-biopsias).
        $cap = UserRole::CAPTURISTA;
        // Personal operativo de recepción: Recepción + Técnico (el técnico hace además "lo de recepción").
        $recepcion = [UserRole::RECEPCION, UserRole::TECNICO];
        // Hospital Escuela: roles docentes de radiología (maestro firma/califica, residente practica).
        $maestro = UserRole::RADIOLOGO_MAESTRO;
        $residente = UserRole::RADIOLOGO_RESIDENTE;
        $docentes = [$maestro, $residente];

        // Gestión administrativa "completa" → solo Admin (Administrativo se limitó a sus 9 pantallas).
        // El Capturista salió de todas (BX-22): son de dirección o de configuración, no de captura.
        Gate::define('ver-reportes', fn (User $u) => $u->role === UserRole::ADMIN);
        Gate::define('gestionar-marketing', fn (User $u) => $u->role === UserRole::ADMIN);
        Gate::define('gestionar-legales', fn (User $u) => $u->role === UserRole::ADMIN);
        // Config de facturación (emisores/CSD, motivos de descuento) → Admin.
        Gate::define('gestionar-facturacion', fn (User $u) => $u->role === UserRole::ADMIN);
        // DICOM / Worklist (infraestructura: AE Title, IP, puerto) → Admin. NO Administrativo.
        Gate::define('gestionar-dicom', fn (User $u) => $u->role === UserRole::ADMIN);
        // Panel de Créditos IA → Admin.
        Gate::define('ver-creditos', fn (User $u) => $u->role === UserRole::ADMIN);

        // Catálogos: Admin + Administrativo + Capturista (este solo da de alta, BX-22).
        Gate::define('gestionar-catalogos', fn (User $u) => $isAny($u, [...$admins, $cap]));
        // Cuentas de usuario (alta, rol, PIN) dentro de Catálogos: Admin + Administrativo (BX-22).
        Gate::define('gestionar-usuarios', fn (User $u) => $isAny($u, $admins));
        Gate::define('ver-finanzas', fn (User $u) => $isAny($u, $admins));
        // El técnico radiólogo gestiona inventario (p. ej. medios de contraste que él mismo prepara).
        Gate::define('gestionar-inventario', fn (User $u) => $isAny($u, [...$admins, UserRole::TECNICO, $cap]));

        // Cobro / POS: admin/administrativo + recepción. El técnico NO cobra ni ve dinero (decisión de
        // producto, 2026-10-24: la lista le oculta el total y el pago). El capturista tampoco: solo captura,
        // sin dinero (BX-22).
        $caja = [...$admins, UserRole::RECEPCION];
        Gate::define('cobrar', fn (User $u) => $isAny($u, $caja));
        // Corte de caja: quien cobra ve SU corte. El de otros cajeros y el corte maestro, solo
        // Admin y Administrativo (Caja, 2026-10-21: Recepción ve únicamente el suyo).
        Gate::define('ver-corte', fn (User $u) => $isAny($u, $caja));
        Gate::define('ver-corte-todos', fn (User $u) => $isAny($u, $admins));
        // Facturación CFDI: los mismos que cobran.
        Gate::define('facturar', fn (User $u) => $isAny($u, $caja));

        // Interpretaciones: escribir y aprobar → médicos (radiólogo / externo) + admin (superusuario).
        // Nota NOM-004: en producción el aprobador/firmante real debe ser el médico; el admin se incluye
        // como superusuario operativo (consistente con escribir-nota-clinica). El sello de autoría queda
        // registrado con el usuario que aprueba.
        // Escribir → médicos + admin + docentes (maestro y residente; el residente solo genera
        // borradores/práctica, no firma — la firma se controla con aprobar-interpretacion).
        Gate::define('escribir-interpretacion', fn (User $u) => $isAny($u, [UserRole::ADMIN, ...$medicos, ...$docentes]));
        // Aprobar/firmar → médicos + admin + maestro (NO el residente: practica pero no firma oficial).
        // Texto preliminar (PA-14): el técnico y Recepción capturan un texto que el radiólogo usa de base,
        // como un «Revisado» previo a la interpretación.
        // No se aprueba ni sale en el PDF.
        Gate::define('escribir-preliminar', fn (User $u) => $isAny($u, [UserRole::TECNICO, UserRole::RECEPCION]));
        Gate::define('aprobar-interpretacion', fn (User $u) => $isAny($u, [UserRole::ADMIN, ...$medicos, $maestro]));
        // Supervisor de interpretaciones: aprueba reportes de estudios asignados a otro radiólogo
        // (sistema anterior: el administrador). Los demás aprueban solo lo suyo (InterpretationPolicy::approve).
        Gate::define('supervisar-interpretaciones', fn (User $u) => $isAny($u, [UserRole::ADMIN, $maestro]));
        // Notas clínicas del expediente (NOM-004): médicos + admin.
        Gate::define('escribir-nota-clinica', fn (User $u) => $isAny($u, [UserRole::ADMIN, ...$medicos]));
        // Apoyo radiológico: adjuntar DICOM, dictado y apoyo IA (MedGemma). Personal de radiología + docentes.
        // PACS (Orthanc): ver imágenes desde el sistema (visor y expediente radiológico). Fuera quedan la
        // dependencia (convenio) y el médico referente: el proxy les daría todo el PACS.
        Gate::define('ver-imagenes', fn (User $u) => $isAny($u, [...$admins, ...$medicos, ...$recepcion, ...$docentes, $cap]));
        // Médico referente (numerales 14 y 66 de la cédula): permiso PROPIO, separado de `ver-imagenes`.
        // Abre las imágenes de los estudios que él envió cuando el centro lo enciende y no se le retiró
        // (App\Support\ReferrerImaging); apagado por omisión. El proxy no se le abre entero: cada vía valida el UID.
        Gate::define('ver-imagenes-referente', fn (User $u) => \App\Support\ReferrerImaging::allows($u));
        // Bandeja de ligado PACS: confirmar, reasignar o descartar emparejamientos dudosos.
        // Quién PUEDE ligar. Por omisión solo el Administrador lo ve (PA-15: la vista `menu.pacs` está
        // apagada por omisión); a los demás de esta lista se les enciende por plantilla de rol o de usuario.
        Gate::define('revisar-pacs', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, UserRole::MEDICO, $maestro]));
        Gate::define('apoyo-radiologia', fn (User $u) => $isAny($u, [...$admins, ...$medicos, UserRole::TECNICO, ...$docentes]));

        // --- Hospital Escuela / docencia ---
        // Gestión docente: programa Residentes Aplicados, calificar, tablero del maestro. Maestro + admin.
        Gate::define('gestionar-docencia', fn (User $u) => $isAny($u, [UserRole::ADMIN, $maestro]));
        // Ver el tablero de Hospital Escuela: solo quien participa (maestro, residente) y el Admin. Los demás
        // roles ya no lo tienen en el menú (PA-15; antes colgaba de ver-interpretaciones).
        Gate::define('ver-docencia', fn (User $u) => $isAny($u, [UserRole::ADMIN, ...$docentes]));
        // Ver TODOS los estudios sin el filtro "solo los míos asignados": admin + docentes (práctica) y el
        // médico radiólogo, que ve la lista completa del día (decisión de producto, 2026-10-24). El médico externo
        // sigue viendo solo lo que tiene asignado.
        Gate::define('ver-todos-estudios', fn (User $u) => $isAny($u, [...$admins, ...$docentes, UserRole::MEDICO]));

        // Acceso por PANTALLA (matriz 2026-06-18). Médico (radiólogo) → SOLO Procedimientos.
        // El médico radiólogo ve la Agenda y la Lista de trabajo en SOLO LECTURA y sin dinero (PA-13).
        // Quien opera (agenda, registra, guarda, entrega) es
        // `operar-agenda` / `operar-worklist`, que no lo incluyen.
        Gate::define('ver-agenda', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, $cap, UserRole::MEDICO]));
        Gate::define('operar-agenda', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, $cap]));
        // AgendaQX (agenda de quirófanos): además de recepción/admin, los MÉDICOS (cirujanos)
        // que programan/consultan sus cirugías. Gateada también por el feature flag quirofano.
        Gate::define('ver-agenda-qx', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, ...$medicos, $cap]));
        Gate::define('ver-worklist', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, $cap, UserRole::MEDICO]));
        Gate::define('operar-worklist', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, $cap]));
        Gate::define('ver-pacientes', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, $cap]));
        // Captura de datos desde la foto de una identificación (IA): solo quien puede dar de alta pacientes, con
        // las reglas de las dos pantallas donde está el botón: Pacientes (`ver-pacientes` y crear en `menu.pacientes`,
        // como `patients.store`) o el alta de estudio con paciente nuevo de la Lista de trabajo (`ver-worklist`,
        // `operar-worklist` y crear en `menu.worklist`, como `studies.store`).
        Gate::define('capturar-identificacion', fn (User $u) => (Gate::forUser($u)->allows('ver-pacientes')
                && \App\Support\ViewAccess::allowsCap($u, 'menu.pacientes', 'crear'))
            || (Gate::forUser($u)->allows('ver-worklist') && Gate::forUser($u)->allows('operar-worklist')
                && \App\Support\ViewAccess::allowsCap($u, 'menu.worklist', 'crear')));
        // Expediente clínico (consulta, adjuntos y captura clínica): quien ve Pacientes y, en la unidad de
        // hemodiálisis, también el MÉDICO: el nefrólogo revisa la evolución antes de su nota (BM-11). En
        // radiología el médico sigue sin Pacientes, como en el sistema anterior.
        Gate::define('ver-expediente', fn (User $u) => Gate::forUser($u)->allows('ver-pacientes')
            || ($u->role === UserRole::MEDICO && config('features.hemodialisis')));
        // Fijar pacientes (M-006): staff clínico interno — incluye médicos y docentes (siguen
        // pacientes), además de recepción/técnico/capturista. Nunca DEPENDENCIA ni el paciente.
        Gate::define('fijar-pacientes', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, ...$medicos, ...$docentes, $cap]));
        Gate::define('ver-interpretaciones', fn (User $u) => $isAny($u, [...$admins, ...$medicos, UserRole::TECNICO, UserRole::DEPENDENCIA, ...$docentes]));
        // Consultar resultados (lista de Procedimientos, PDF del reporte y envío al paciente): los de
        // `ver-interpretaciones` y además Recepción, que imprime y entrega en mostrador lo aprobado
        // (paridad con el sistema anterior, decisión de producto, 2026-10-24). Es solo lectura: los borradores siguen
        // tras InterpretationPolicy y las acciones del procedimiento conservan sus propios gates.
        // MF-03: el médico referente (DOCTOR) consulta los resultados aprobados de los estudios que envió,
        // y nada más; AccountScope y CuentaExternaSoloConsulta lo acotan.
        Gate::define('consultar-interpretaciones', fn (User $u) => $isAny($u, [...$admins, ...$medicos, UserRole::TECNICO, UserRole::RECEPCION, UserRole::DEPENDENCIA, UserRole::DOCTOR, ...$docentes]));

        // --- Acciones transversales (solo-agregar del capturista + candado de borrado) ---
        // Editar (PUT/PATCH de datos): todos MENOS capturista y dependencia (que solo ven/agregan).
        Gate::define('editar', fn (User $u) => ! $isAny($u, [$cap, UserRole::DEPENDENCIA, UserRole::DOCTOR]));
        // Eliminar registros: SOLO Admin + Administrativo. (Los datos clínicos núcleo —paciente,
        // estudio/procedimiento, interpretación— no tienen ruta de borrado: nadie los elimina.)
        Gate::define('eliminar', fn (User $u) => $isAny($u, $admins));

        // Ver datos de otra sucursal (consolidado): solo Admin. Los demás quedan a su branch_id.
        Gate::define('ver-todas-sucursales', fn (User $u) => $u->role === UserRole::ADMIN);

        // Cancelar un estudio (con motivo): solo el Administrador, como en el sistema anterior, donde solo
        // él eliminaba estudios (paridad, decisión de producto, 2026-10-24). Recepción borra citas Agendadas desde la
        // agenda (`editar-citas`, PA-03), que no es cancelar un estudio registrado.
        Gate::define('cancelar-estudio', fn (User $u) => $u->role === UserRole::ADMIN);
        // Agenda (PA-03): editar, mover, redimensionar y borrar citas Agendadas: Recepción y Admin;
        // Administrativo hereda lo de Recepción. El técnico y el capturista solo agendan.
        Gate::define('editar-citas', fn (User $u) => $isAny($u, [...$admins, UserRole::RECEPCION]));
        // Modificar un estudio ya registrado o cobrado (servicios, convenio, fecha, médico que envía,
        // notas): solo el Administrador. Los demás editan lo Agendado sin cobro y, después, solo cambian
        // el técnico y el radiólogo asignados.
        Gate::define('editar-estudio-registrado', fn (User $u) => $u->role === UserRole::ADMIN);

        // Entregar resultados (pestaña de entrega en /main): mismo personal de recepción + admin. El
        // capturista no entrega ni emite enlaces al paciente: es operación, no captura (BX-22).
        Gate::define('entregar-resultados', fn (User $u) => $isAny($u, [...$admins, ...$recepcion]));

        // --- Unificación de expedientes duplicados (feat/pacientes) ---
        // Unificar y revertir: Recepción, Administrativo y Admin. NO Técnico ni Capturista (solo-agregar):
        // unificar reasigna PHI entre expedientes.
        Gate::define('unificar-pacientes', fn (User $u) => $isAny($u, [UserRole::ADMIN, UserRole::ADMINISTRATIVO, UserRole::RECEPCION]));

        // --- Biopsias (procedimientos intervencionistas guiados por imagen) ---
        // Ver el módulo y su tablero de seguridad: todo el personal del caso (no residentes, dependencia
        // ni capturista, BX-26).
        Gate::define('ver-biopsias', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, ...$medicos, $maestro]));
        // Realizar y FIRMAR (preprocedimiento clínico, pausa, muestras, nota NOM-004, correlación):
        // el radiólogo. Admin como superusuario operativo (mismo criterio que escribir-nota-clinica).
        Gate::define('realizar-biopsia', fn (User $u) => $isAny($u, [UserRole::ADMIN, ...$medicos, $maestro]));
        // Logística de patología (envíos, acuse del laboratorio, captura del resultado, notificación
        // al paciente y cumplimiento de la recomendación): recepción, con el radiólogo y admin.
        // El capturista solo consulta el módulo: la logística (firmas, recepción, avisos) no es captura (BX-22).
        Gate::define('registrar-envio-patologia', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, ...$medicos, $maestro]));
        // ── Hemodiálisis (bandera de instancia features.hemodialisis) ─────────────────────
        // Ver el tablero de turnos, las sesiones y su nota: personal de la unidad (no dependencia).
        Gate::define('ver-hemodialisis', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, ...$medicos, $cap]));
        // Agendar esquemas y sesiones sueltas, administrar puestos: recepción y supervisión
        // (el técnico/enfermería incluido). Mover o cancelar exige además `editar` (capturista no).
        Gate::define('agendar-hemodialisis', fn (User $u) => $isAny($u, [...$admins, ...$recepcion, $cap]));
        // Capturar la parte de enfermería de la nota: enfermería (rol Técnico), médicos y admin.
        Gate::define('registrar-sesion-hemodialisis', fn (User $u) => $isAny($u, [UserRole::ADMIN, UserRole::TECNICO, ...$medicos]));
        // Firmar la parte de enfermería: enfermería (rol Técnico); admin como superusuario operativo.
        Gate::define('firmar-hemodialisis-enfermeria', fn (User $u) => $isAny($u, [UserRole::ADMIN, UserRole::TECNICO]));
        // Escribir y firmar la parte médica (cierra y sella la nota): el nefrólogo; admin igual que
        // en escribir-nota-clinica.
        Gate::define('firmar-hemodialisis-medico', fn (User $u) => $isAny($u, [UserRole::ADMIN, ...$medicos]));

        // ── Caja (feat/caja) ─────────────────────────────────────────────────────────────
        // Supervisor de caja: cierra el corte de cualquier cajero y corrige cobros ajenos de cortes
        // abiertos. Un corte CERRADO solo lo corrige el Admin (`es-admin`), con bitácora.
        Gate::define('supervisar-caja', fn (User $u) => $isAny($u, $admins));
        // Tarjeta de cliente frecuente: ajustes manuales (tope ±500, motivo) y reversos.
        Gate::define('ajustar-puntos', fn (User $u) => $isAny($u, $admins));

        // ── Ilustración para paciente (mastografía) ─────────────────────────────────────
        // La genera, aprueba y muestra el médico que interpreta (radiólogo, externo, maestro) y el
        // admin como superusuario operativo. NO residentes (no firman), técnicos, recepción,
        // capturista, administrativo ni dependencia. El alcance por estudio (radiólogo asignado,
        // unidad) lo pone StudyIllustrationPolicy.
        Gate::define('ilustrar-mastografia', fn (User $u) => $isAny($u, [UserRole::ADMIN, ...$medicos, $maestro]));
    }
}

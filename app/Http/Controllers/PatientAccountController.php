<?php

namespace App\Http\Controllers;

use App\Enums\StudyStatus;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\PatientLoginCode;
use App\Models\PatientUser;
use App\Models\PatientUserChannel;
use App\Models\PatientUserLink;
use App\Models\Study;
use App\Support\ResultPortalSession;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Cuenta persistente del paciente (guard 'patient'): identidad estable + canales
 * múltiples + vínculos a expedientes (self/representante/tutor). Passwordless-primero
 * (OTP por correo) con contraseña OPCIONAL. Historial completo + trazabilidad para el
 * paciente. Ver docs/portal-resultados.md.
 */
class PatientAccountController extends Controller
{
    private const OTP_TTL_MINUTES = 10;

    /** Expediente que espera ligarse a una cuenta existente hasta que se verifique su correo. */
    private const VINCULO_PENDIENTE = 'portal_vinculo_pendiente';

    /** Cuenta nueva que espera a que se verifique su correo (expediente, correo, nombre y hash de la clave). */
    private const ALTA_PENDIENTE = 'portal_alta_pendiente';

    /** Lo que el paciente ve de su bitácora. */
    public const TRACEABLE_ACTIONS = [
        'PATIENT_PORTAL_TOKEN_OPENED', 'PATIENT_PORTAL_TOKEN_ACCESS', 'PATIENT_PORTAL_2FA_FAILED',
        'PATIENT_PORTAL_TOKEN_LOCKED', 'PATIENT_PORTAL_TOKEN_REJECTED', 'PATIENT_ACCOUNT_LOGIN',
        'RESULT_REPORT_VIEW', 'RESULT_PDF_VIEW', 'RESULT_PDF_DOWNLOAD', 'RESULT_IMAGES_VIEW',
        'RESULT_TOKEN_ISSUED', 'RESULT_TOKEN_REISSUED', 'RESULT_FICHA_PRINTED', 'RESULT_TOKEN_REVOKED',
    ];

    // ---------------------------------------------------------------- Alta (claim)

    /** Formulario "Crear mi cuenta" — solo dentro de una sesión de token (2º factor ya superado). */
    public function showClaim(Request $request): Response|RedirectResponse
    {
        if (! ResultPortalSession::token()) {
            return redirect()->route('results.portal');
        }
        $patient = Patient::findOrFail(session('patient_auth_id'));

        return Inertia::render('PortalClaim', [
            'suggestedEmail' => $patient->email,
        ]);
    }

    /**
     * «Crear mi cuenta» desde la sesión de token vigente (el paciente ya probó su identidad con
     * token + 2º factor). En ningún caso crea ni abre la cuenta aquí: manda un código al correo y
     * todo se completa en verifyCode, cuando quien lo pidió demuestra que recibe ese correo.
     *  - Correo de una cuenta (canal verificado): el expediente se liga a esa cuenta al verificar.
     *  - Correo nuevo (o un canal que otra cuenta agregó y nunca comprobó): la cuenta, el canal
     *    verificado y la liga nacen al verificar; la contraseña opcional se guarda ya cifrada.
     */
    public function claim(Request $request): RedirectResponse
    {
        // La sesión de enlace sigue vigente (token no vencido, revocado ni bloqueado): ventana de 72 h.
        if (! ResultPortalSession::token()) {
            return redirect()->route('results.portal');
        }

        $data = $request->validate([
            'email' => 'required|email:rfc',
            'password' => 'nullable|string|min:8|confirmed',
            'name' => 'nullable|string|max:120',
        ]);

        $email = mb_strtolower(trim($data['email']));
        $patient = Patient::findOrFail(session('patient_auth_id'));

        // Si ese correo ya es de otra cuenta, NO se entra a ella ni se liga nada: quien lo escribe tiene
        // que probar que recibe ese correo. Antes se abría sesión directo (`loginUsingId`): con su propio
        // enlace y su fecha de nacimiento, cualquiera entraba a la cuenta de otro paciente escribiendo su
        // correo, con su historial e imágenes (revisión del 28-nov-2026; mismo arreglo que otro sistema de
        // la familia del 23-nov). Ahora se manda a ese correo el código del inicio de sesión y el expediente se liga al
        // verificarlo (verifyCode).
        $existing = PatientUserChannel::where('type', 'email')->where('value', $email)->first();
        // La sesión del enlace NO se cierra aquí (29-nov-2026, H6): el enlace es de un solo uso y ya quedó
        // canjeado; si el código falla o vence, el paciente sigue en esa sesión y pide otro sin repetir todo.
        // Se cierra cuando el alta o la liga terminan (completarAlta, verifyCode).
        session()->forget([self::VINCULO_PENDIENTE, self::ALTA_PENDIENTE]);
        // El hash de la contraseña se calcula en los DOS caminos (29-nov-2026, H4): si solo se calculaba con
        // correo nuevo, el tiempo de respuesta delataba si el correo ya tenía cuenta.
        $hashClave = ! empty($data['password']) ? Hash::make($data['password']) : null;

        if ($existing && $existing->verified_at !== null) {
            session()->put(self::VINCULO_PENDIENTE, ['patient_id' => $patient->id, 'email' => $email]);
            $this->emitirCodigo($existing->patient_user_id, $email);

            // Bitácora del intento: qué expediente pidió ligarse a qué cuenta. Sin el código ni el correo.
            AuditLog::create([
                'user_id' => null, 'action' => 'PATIENT_ACCOUNT_CLAIM_EXISTING',
                'patient_id' => $patient->id, 'model_type' => PatientUser::class, 'model_id' => $existing->patient_user_id,
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);
        } else {
            // Correo nuevo: la cuenta todavía NO nace. Antes nacía aquí con el correo dado por verificado,
            // y cualquiera preparaba una cuenta (con su contraseña) usando el correo de otro paciente; cuando
            // ese paciente reclamaba su expediente, caía en la cuenta ajena (revisión del 28-nov-2026).
            session()->put(self::ALTA_PENDIENTE, [
                'patient_id' => $patient->id,
                'email' => $email,
                'name' => $data['name'] ?? $patient->first_name,
                'password_hash' => $hashClave,
            ]);
            $this->emitirCodigo(null, $email);

            AuditLog::create([
                'user_id' => null, 'action' => 'PATIENT_ACCOUNT_CLAIM_NEW',
                'patient_id' => $patient->id, 'model_type' => PatientUser::class,
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);
        }

        // La misma respuesta en los dos casos: no revela si el correo ya tenía cuenta.
        return redirect()->route('portal.login')
            ->with('status', 'code_sent')
            ->with('otp_email', $email);
    }

    /**
     * Segunda mitad de «Crear mi cuenta» con correo nuevo: el código (sin cuenta) se verificó en el
     * mismo navegador que pidió el alta. Crea la cuenta, el canal ya verificado y la liga.
     */
    private function completarAlta(Request $request, string $email, PatientLoginCode $record): RedirectResponse
    {
        $alta = session()->pull(self::ALTA_PENDIENTE);
        if (! is_array($alta) || ($alta['email'] ?? null) !== $email
            || empty($alta['patient_id']) || ! Patient::whereKey((int) $alta['patient_id'])->exists()) {
            return redirect()->route('portal.login')
                ->with('error', 'Ese código ya no sirve para crear la cuenta. Abra de nuevo su enlace de resultados.')
                ->with('otp_email', $email);
        }
        $patientId = (int) $alta['patient_id'];

        $canal = PatientUserChannel::where('type', 'email')->where('value', $email)->first();
        if ($canal && $canal->verified_at !== null) {
            // Mientras tanto ese correo quedó comprobado en otra cuenta: ni se duplica ni se entra a ella.
            return redirect()->route('portal.login')
                ->with('error', 'Ese correo ya tiene una cuenta. Solicite un código para entrar con ella.')
                ->with('otp_email', $email);
        }

        $account = DB::transaction(function () use ($alta, $email, $patientId, $canal, $request) {
            $account = PatientUser::create([
                'name' => $alta['name'] ?? null,
                'password' => $alta['password_hash'] ?? null, // ya cifrada (el cast no la vuelve a cifrar)
            ]);
            if ($canal) {
                // Un canal que otra cuenta agregó y nunca comprobó: lo toma quien sí demostró recibir el correo.
                $anterior = (int) $canal->patient_user_id;
                $canal->forceFill(['patient_user_id' => $account->id, 'verified_at' => now(), 'is_primary' => true])->save();
                AuditLog::create([
                    'user_id' => null, 'action' => 'PATIENT_CHANNEL_RECLAIMED',
                    'patient_id' => $patientId, 'model_type' => PatientUserChannel::class, 'model_id' => $canal->id,
                    'old_values' => ['patient_user_id' => $anterior], 'new_values' => ['patient_user_id' => $account->id],
                    'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
                ]);
            } else {
                PatientUserChannel::create([
                    'patient_user_id' => $account->id, 'type' => 'email', 'value' => $email,
                    'verified_at' => now(), // verificado: el código llegó a este correo
                    'is_primary' => true,
                ]);
            }
            $relacion = $this->ligarDesdeElPortal($account->id, $patientId);

            return [$account, $relacion];
        });
        [$account, $relacion] = $account;
        // El código del alta cuenta como la prueba del correo de esta cuenta (no se volverá a tratar como
        // «primera prueba» ni se anulará la contraseña que el dueño acaba de poner).
        $record->forceFill(['patient_user_id' => $account->id])->save();

        Auth::guard('patient')->login($account);
        session(['portal_sesion_desde' => now()->getTimestamp()]);
        ResultPortalSession::forget(); // el alta o la liga terminaron: se cierra la sesión del enlace
        $account->forceFill(['last_login_at' => now()])->save();

        AuditLog::create([
            'user_id' => null, 'action' => 'PATIENT_ACCOUNT_CREATED',
            'patient_id' => $patientId, 'model_type' => PatientUser::class, 'model_id' => $account->id,
            'new_values' => ['relationship' => $relacion],
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return redirect()->route('portal.home')->with('success', '¡Su cuenta está lista! Aquí verá todos sus estudios.');
    }

    // ---------------------------------------------------------------- Login passwordless

    public function showLogin(Request $request): Response
    {
        return Inertia::render('PortalLogin', [
            'status' => session('status'),
            'error' => session('error'),
            'otpEmail' => session('otp_email'),
        ]);
    }

    /** Envía un código OTP al correo si existe una cuenta con ese canal (respuesta neutra). */
    public function sendCode(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => 'required|email:rfc']);
        $email = mb_strtolower(trim($data['email']));

        // Solo un canal verificado recibe códigos de acceso: uno agregado sin comprobar no abre la cuenta.
        $channel = PatientUserChannel::where('type', 'email')->where('value', $email)->whereNotNull('verified_at')->first();
        if ($channel) {
            $this->emitirCodigo($channel->patient_user_id, $email);
        } elseif (($alta = session(self::ALTA_PENDIENTE)) && ($alta['email'] ?? null) === $email) {
            // Alta pendiente en ESTE navegador (H6): otro código para terminarla, sin repetir lo capturado.
            $this->emitirCodigo(null, $email);
        }

        return redirect()->route('portal.login')
            ->with('status', 'code_sent')
            ->with('otp_email', $email);
    }

    /** Verifica el OTP y arranca la sesión del paciente. */
    public function verifyCode(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => 'required|email:rfc',
            'code' => 'required|string',
        ]);
        $email = mb_strtolower(trim($data['email']));

        $record = PatientLoginCode::where('channel_type', 'email')
            ->where('channel_value', $email)
            ->whereNull('used_at')
            ->latest('id')->first();

        if (! $record || ! $record->isUsable() || ! Hash::check($data['code'], $record->code_hash)) {
            if ($record) { $record->increment('attempts'); }
            return redirect()->route('portal.login')->with('error', 'El código es incorrecto o expiró. Revíselo o pida uno nuevo.')->with('status', 'code_sent')->with('otp_email', $email);
        }

        $record->forceFill(['used_at' => now()])->save();

        // Código de alta (sin cuenta todavía): la cuenta nace aquí.
        if ($record->patient_user_id === null) {
            return $this->completarAlta($request, $email, $record);
        }

        // El código abre la cuenta solo si ese correo sigue siendo un canal verificado de ESA cuenta.
        $canalVigente = PatientUserChannel::where('type', 'email')->where('value', $email)
            ->where('patient_user_id', $record->patient_user_id)->whereNotNull('verified_at')->exists();
        if (! $canalVigente) {
            return redirect()->route('portal.login')->with('error', 'El código es incorrecto o expiró. Revíselo o pida uno nuevo.')->with('status', 'code_sent')->with('otp_email', $email);
        }
        $account = PatientUser::findOrFail($record->patient_user_id);

        // Primera prueba del correo de esta cuenta (29-nov-2026, H2). Antes las cuentas nacían con el correo
        // dado por verificado sin probarlo: alguien pudo plantar una con el correo de otro y su contraseña.
        // Ahora que el dueño demostró recibir ese correo, la contraseña anterior se anula y las demás
        // sesiones de la cuenta se cierran (CierraSesionesAnterioresDelPortal) antes de ligar nada.
        $primeraPrueba = ! PatientLoginCode::where('channel_type', 'email')->where('channel_value', $email)
            ->where('patient_user_id', $account->id)->whereNotNull('used_at')->whereKeyNot($record->id)->exists();
        $avisoSeguridad = null;
        if ($primeraPrueba) {
            $teniaClave = $account->hasPassword();
            $account->forceFill(['password' => null, 'sesiones_desde' => now(), 'remember_token' => \Illuminate\Support\Str::random(60)])->save();
            AuditLog::create([
                'user_id' => null, 'action' => 'PATIENT_ACCOUNT_FIRST_PROOF',
                'model_type' => PatientUser::class, 'model_id' => $account->id,
                'new_values' => ['contrasena_anulada' => $teniaClave, 'sesiones_cerradas' => true],
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);
            $avisoSeguridad = $teniaClave
                ? 'Por seguridad cerramos las demás sesiones de su cuenta y desactivamos la contraseña anterior: entre con código.'
                : 'Por seguridad cerramos las demás sesiones de su cuenta.';
        }

        // «Crear mi cuenta» con un correo que ya tenía cuenta deja el expediente pendiente: se liga
        // aquí, cuando quien lo pidió demostró que recibe el correo de ESA cuenta. Cualquier
        // verificación correcta consume la liga pendiente; si el correo no coincide, se descarta.
        $pendiente = session()->pull(self::VINCULO_PENDIENTE);
        // Entra una cuenta: un alta pendiente de otro correo (con el hash de su contraseña) no se queda en la sesión (H8).
        session()->forget(self::ALTA_PENDIENTE);
        if (is_array($pendiente) && ($pendiente['email'] ?? null) === $email
            && ! empty($pendiente['patient_id']) && Patient::whereKey((int) $pendiente['patient_id'])->exists()) {
            // Si ya había liga (activa o revocada) se deja tal cual; si no, nace como propia o, para un menor, de tutor.
            if ($relacion = $this->ligarDesdeElPortal($account->id, (int) $pendiente['patient_id'])) {
                AuditLog::create([
                    'user_id' => null, 'action' => 'PATIENT_ACCOUNT_LINKED',
                    'patient_id' => (int) $pendiente['patient_id'], 'model_type' => PatientUser::class, 'model_id' => $account->id,
                    'new_values' => ['relationship' => $relacion],
                    'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
                ]);
            }
        }

        // Sin «recordarme» forzado: la cookie duraba años y, en un equipo compartido, el siguiente
        // entraba al historial ajeno sin código. La sesión dura lo que la sesión del navegador.
        // (login() ya cambia el id de sesión: SessionGuard::updateSession regenera.)
        Auth::guard('patient')->login($account, $request->boolean('remember'));
        session(['portal_sesion_desde' => now()->getTimestamp()]);
        ResultPortalSession::forget(); // el alta o la liga terminaron: se cierra la sesión del enlace
        $account->forceFill(['last_login_at' => now()])->save();

        AuditLog::create([
            'user_id' => null, 'action' => 'PATIENT_ACCOUNT_LOGIN',
            'model_type' => PatientUser::class, 'model_id' => $account->id,
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return redirect()->route('portal.home')->with('success', $avisoSeguridad);
    }

    /** Login con contraseña (si la cuenta la tiene configurada). */
    public function loginPassword(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => 'required|email:rfc', 'password' => 'required|string']);
        $email = mb_strtolower(trim($data['email']));

        // Solo por un canal verificado: un correo agregado sin comprobar no sirve para entrar.
        $channel = PatientUserChannel::where('type', 'email')->where('value', $email)->whereNotNull('verified_at')->first();
        $account = $channel ? PatientUser::find($channel->patient_user_id) : null;

        if (! $account || ! $account->hasPassword() || ! Hash::check($data['password'], $account->password)) {
            return redirect()->route('portal.login')->with('error', 'Correo o contraseña incorrectos.')->with('otp_email', $email);
        }

        // Con contraseña nunca se liga un expediente: lo pendiente en este navegador se descarta (H2).
        session()->forget([self::VINCULO_PENDIENTE, self::ALTA_PENDIENTE]);

        // Igual que con código: sin «recordarme» forzado.
        Auth::guard('patient')->login($account, $request->boolean('remember'));
        session(['portal_sesion_desde' => now()->getTimestamp()]);
        $account->forceFill(['last_login_at' => now()])->save();
        return redirect()->route('portal.home');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('patient')->logout();
        ResultPortalSession::forget();
        return redirect()->route('portal.login');
    }

    // ---------------------------------------------------------------- Portal (logueado)

    /** Portal persistente: historial de TODOS los expedientes ligados + trazabilidad. */
    public function home(Request $request): Response
    {
        $account = Auth::guard('patient')->user();
        $patientIds = $account->accessiblePatientIds();

        $studies = Study::with(['studyTypes', 'branch', 'patient:id,first_name,paternal_last_name,maternal_last_name',
                'interpretations' => fn ($q) => $q->where('status', StudyStatus::APROBADO)])
            ->whereIn('patient_id', $patientIds)
            ->portalVisible() // solo de unidades con portal de resultados
            ->orderByDesc('study_date')->get();
        // Biopsias: marca has_biopsy_result en los estudios con resultado de biopsia firmado.
        app(\App\Services\BiopsyResultPdfService::class)->mark($studies);

        // Expedientes ligados (self / representado / tutelado).
        $links = PatientUserLink::with('patient:id,first_name,paternal_last_name,maternal_last_name,birth_date')
            ->where('patient_user_id', $account->id)->whereNull('revoked_at')->get()
            ->map(function ($l) {
                // Vínculo a un expediente unificado (alias): se muestra el vigente.
                $currentId = Patient::currentIdFor((int) $l->patient_id);
                $patient = $currentId === (int) $l->patient_id ? $l->patient : Patient::find($currentId);

                return ['patient_id' => $currentId, 'name' => $patient?->fullName, 'relationship' => $l->relationship];
            })
            ->unique('patient_id')
            ->values();

        // Trazabilidad: accesos a los expedientes del paciente (append-only audit_log): aperturas de
        // enlaces, 2º factor, vistas y descargas, imágenes, y enlaces emitidos o revocados por la clínica.
        $accessLog = AuditLog::whereIn('patient_id', $patientIds)
            ->whereIn('action', self::TRACEABLE_ACTIONS)
            ->orderByDesc('id')->limit(100)->get()
            ->map(fn ($a) => [
                'action' => $a->action,
                'study_id' => $a->study_id,
                'via' => $a->new_values['via'] ?? null,
                'by_staff' => $a->user_id !== null,
                'ip' => $a->ip_address,
                'at' => optional($a->created_at)->toIso8601String(),
            ]);

        // Caja (feat/caja): saldo de la tarjeta de cliente frecuente de cada expediente ligado.
        $loyaltyService = app(\App\Domain\Loyalty\Services\LoyaltyService::class);
        $balances = $loyaltyService::enabled() ? $loyaltyService->balancesFor($links->pluck('patient_id')->all()) : [];
        $loyalty = $links->filter(fn ($l) => array_key_exists($l['patient_id'], $balances))
            ->map(fn ($l) => ['patient_id' => $l['patient_id'], 'name' => $l['name'], 'balance' => $balances[$l['patient_id']]])
            ->values();

        return Inertia::render('PortalHome', [
            'loyalty' => $loyalty,
            'account' => ['id' => $account->id, 'name' => $account->name, 'has_password' => $account->hasPassword()],
            'channels' => $account->channels()->get(['id', 'type', 'value', 'verified_at', 'is_primary']),
            'links' => $links,
            'studies' => $studies,
            'accessLog' => $accessLog,
            'successMessage' => session('success'),
        ]);
    }

    /** Agregar un canal de contacto nuevo (p. ej. tras cambiar de número/correo). */
    public function addChannel(Request $request): RedirectResponse
    {
        $account = Auth::guard('patient')->user();
        $data = $request->validate(['type' => 'required|in:email,phone', 'value' => 'required|string|max:150']);
        $value = mb_strtolower(trim($data['value']));

        if (PatientUserChannel::where('type', $data['type'])->where('value', $value)->exists()) {
            return back()->with('error', 'Ese contacto ya está registrado.');
        }
        PatientUserChannel::create([
            'patient_user_id' => $account->id, 'type' => $data['type'], 'value' => $value,
            'verified_at' => null, 'is_primary' => false,
        ]);
        // Queda sin verificar: no recibe códigos ni sirve para entrar hasta que se compruebe.
        return back()->with('success', 'Contacto agregado sin confirmar: todavía no sirve para entrar al portal.');
    }

    /**
     * Genera un código de un solo uso y lo manda al correo (solo se guarda su hash). Con cuenta, el
     * código entra a ella; sin cuenta (null), solo completa el alta pendiente en el mismo navegador.
     */
    private function emitirCodigo(?int $accountId, string $email): void
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        PatientLoginCode::create([
            'channel_type' => 'email', 'channel_value' => $email,
            'code_hash' => Hash::make($code), 'patient_user_id' => $accountId,
            'expires_at' => now()->addMinutes(self::OTP_TTL_MINUTES),
        ]);
        $clinica = brand('clinic_name');
        // El código de ALTA dice qué se pidió y que no se comparta (H8): quien lo recibe sin haberlo pedido sabe
        // que alguien intentó crear una cuenta con su correo. El de ACCESO también dice que no se comparta
        // (segunda revisión, 29-nov-2026): es la llave de la cuenta.
        $texto = $accountId === null
            ? "Alguien pidió crear una cuenta en el portal de pacientes de {$clinica} con este correo.\n\n"
                ."Si fue usted, su código es: {$code}\nVence en ".self::OTP_TTL_MINUTES." minutos.\n\n"
                ."No comparta este código con nadie: el personal de la clínica nunca se lo pedirá.\n"
                .'Si usted no lo pidió, ignore este correo: sin el código no se crea ninguna cuenta.'
            : "Su código de acceso al portal de pacientes de {$clinica} es: {$code}\nVence en ".self::OTP_TTL_MINUTES." minutos.\n\n"
                ."No comparta este código con nadie: el personal de la clínica nunca se lo pedirá.\n"
                .'Si usted no lo solicitó, ignore este correo: sin el código nadie entra a su cuenta.';
        $asunto = $accountId === null ? 'Código para crear su cuenta · ' : 'Su código de acceso · ';
        try {
            Mail::raw($texto, fn ($m) => $m->to($email)
                ->from((string) config('mail.from.address'), $clinica)
                ->subject($asunto.$clinica));
        } catch (\Throwable $e) {
            // La respuesta del servidor de correo suele repetir el destinatario: solo clase, código y longitud.
            Log::error('Fallo al enviar OTP del portal', \App\Support\ThirdPartyLog::exception($e));
        }
    }

    // ---------------------------------------------------------------- Representante / menores (D)

    /** Vincula un expediente a la cuenta como representante o tutor (staff autoriza). */
    private function linkPatient(int $accountId, int $patientId, string $relationship, ?int $byUser = null): void
    {
        PatientUserLink::updateOrCreate(
            ['patient_user_id' => $accountId, 'patient_id' => $patientId],
            ['relationship' => $relationship, 'consent_at' => now(), 'revoked_at' => null, 'created_by_user_id' => $byUser]
        );
    }

    /**
     * Liga que pide el propio paciente desde el portal (sin personal), tras probar enlace y correo.
     * A diferencia de linkPatient (personal), NUNCA toca una liga que ya existe: no la vuelve «self», no le
     * quita quién la creó y no la reactiva si estaba revocada (eso es del personal). El expediente de un
     * menor de edad se liga como tutor, no como propio, para que la mayoría de edad lo revoque.
     * Devuelve la relación creada, o null si ya había liga (29-nov-2026).
     */
    private function ligarDesdeElPortal(int $accountId, int $patientId): ?string
    {
        if (PatientUserLink::where('patient_user_id', $accountId)->where('patient_id', $patientId)->exists()) {
            return null;
        }
        $nacimiento = Patient::whereKey($patientId)->value('birth_date');
        $esMenor = $nacimiento !== null && Carbon::parse($nacimiento)->age < 18;
        $relacion = $esMenor ? 'tutor' : 'self';
        PatientUserLink::create([
            'patient_user_id' => $accountId, 'patient_id' => $patientId, 'relationship' => $relacion,
            'consent_at' => now(), 'revoked_at' => null, 'created_by_user_id' => null,
        ]);

        return $relacion;
    }

    /**
     * Staff: vincula un expediente a una cuenta existente como representante o tutor
     * (consentimiento registrado). El paciente representado aparecerá en el portal de esa cuenta.
     */
    public function linkRepresentative(Request $request): RedirectResponse
    {
        if (! Auth::guard('web')->check()) {
            abort(403);
        }
        $data = $request->validate([
            'patient_user_id' => 'required|integer|exists:patient_users,id',
            'patient_id' => 'required|integer|exists:patients,id',
            'relationship' => 'required|in:representative,tutor',
        ]);

        // Unidad (29-nov-2026, H7): el paciente no tiene unidad propia; cuenta la de sus estudios (también los
        // de un expediente unificado). Si no tiene estudios en la unidad de quien liga (o en ninguna, si ve
        // todas), se rechaza.
        $unidad = Auth::guard('web')->user()->scopedBranch(null);
        $enSuUnidad = Study::where('patient_id', Patient::currentIdFor((int) $data['patient_id']))
            ->when($unidad !== null, fn ($q) => $q->where('branch_id', $unidad))
            ->exists();
        abort_unless($enSuUnidad, 403, 'Ese expediente no tiene estudios en su unidad.');

        $this->linkPatient($data['patient_user_id'], $data['patient_id'], $data['relationship'], Auth::id());

        AuditLog::create([
            'user_id' => Auth::id(), 'action' => 'PATIENT_REPRESENTATIVE_LINKED',
            'patient_id' => $data['patient_id'],
            'new_values' => ['patient_user_id' => $data['patient_user_id'], 'relationship' => $data['relationship']],
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', 'Vínculo de acceso creado con consentimiento registrado.');
    }

    /** Transición a la mayoría de edad: revoca los vínculos de tutor de un expediente. */
    public function transitionToAdult(Request $request, int $patientId): RedirectResponse
    {
        // Solo staff clínico (guard web) puede ejecutar la transición.
        if (! Auth::guard('web')->check()) {
            abort(403);
        }
        $affected = PatientUserLink::where('patient_id', $patientId)
            ->where('relationship', 'tutor')->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        AuditLog::create([
            'user_id' => Auth::id(), 'action' => 'PATIENT_TUTOR_LINKS_REVOKED',
            'patient_id' => $patientId, 'new_values' => ['revoked_links' => $affected],
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', "Transición a mayoría de edad aplicada: {$affected} acceso(s) de tutor revocado(s).");
    }
}

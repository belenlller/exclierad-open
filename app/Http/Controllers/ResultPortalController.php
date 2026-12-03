<?php

namespace App\Http\Controllers;

use App\Enums\StudyStatus;
use App\Mail\PortalAccessLinkMail;
use App\Models\AuditLog;
use App\Models\Interpretation;
use App\Models\Patient;
use App\Models\ResultToken;
use App\Models\Study;
use App\Services\BiopsyResultPdfService;
use App\Services\InterpretationPdfService;
use App\Support\ClinicalHtmlSanitizer;
use App\Support\PacsViewerGrant;
use App\Support\PatientResultAccess;
use App\Support\ResultPortalSession;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Portal público de resultados (resultados.<dominio>). Semántica en docs/portal-resultados.md.
 *
 * NO existe login de paciente con ID + fecha de nacimiento. El único
 * acceso sin cuenta es un token opaco de UN estudio (QR del PDF, correo, WhatsApp, ficha de recepción
 * o magic-link de autoservicio) más el 2º factor (fecha de nacimiento) en CADA apertura. La sesión que
 * abre se limita a ese estudio: el historial completo es solo con cuenta.
 */
class ResultPortalController extends Controller
{
    /** Máximo de pacientes distintos a los que se envía enlace por un mismo correo. */
    private const MAX_LINKS_PER_REQUEST = 5;

    /**
     * Parámetros de enlace que este portal no emite. Solo sirven para reconocer, en la portada, un enlace o
     * QR que el sistema no acepta y avisar que ya no es válido.
     */
    private const UNRECOGNIZED_LINK_PARAMS = ['c', 'token', 'username', 'sha1', 'sha1token', 'usuario'];

    /**
     * Portada: cómo se entra (enlace o QR), solicitar enlace por correo y qué hacer si el enlace o el
     * QR no funciona. Sin credenciales.
     */
    public function index(Request $request): Response|RedirectResponse
    {
        if (ResultPortalSession::token()) {
            return redirect()->route('results.dashboard');
        }

        // Llegó con un enlace que este portal no reconoce: se le dice que ya no es válido y cómo pedir uno
        // nuevo; el valor del parámetro NO se guarda.
        $unrecognizedLink = collect(self::UNRECOGNIZED_LINK_PARAMS)->contains(fn ($p) => $request->query->has($p));
        if ($unrecognizedLink) {
            AuditLog::create([
                'user_id' => null,
                'action' => 'PORTAL_UNRECOGNIZED_LINK_SEEN',
                'new_values' => ['params' => array_values(array_intersect(self::UNRECOGNIZED_LINK_PARAMS, array_keys($request->query())))],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        }

        return Inertia::render('ResultPortal', [
            'error' => session('error'),
            'success' => session('success'),
            'status' => session('status'),
            'unrecognizedLink' => $unrecognizedLink,
        ]);
    }

    /**
     * Magic-link de autoservicio: si el correo es de un paciente con estudios, se le envía un enlace
     * nuevo (7 días) a su estudio más reciente. Respuesta SIEMPRE neutra (anti-enumeración) y la ruta
     * lleva throttle:3,1. Varios pacientes con el mismo correo (familiares): un correo por paciente
     * (máx. 5); cada enlace abre solo el estudio de ese paciente.
     */
    public function requestLink(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email' => 'required|email:rfc',
        ]);

        $email = mb_strtolower(trim($validated['email']));

        AuditLog::create([
            'user_id' => null,
            'action' => 'PORTAL_LINK_REQUESTED',
            'new_values' => ['email' => $email],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $patients = Patient::where('email', $email)
            ->vigentes() // un alias no recibe enlaces: sus estudios ya están en el vigente
            ->whereHas('studies', fn ($q) => $q->portalVisible())
            ->orderByDesc('id')
            ->limit(self::MAX_LINKS_PER_REQUEST)
            ->get();

        foreach ($patients as $patient) {
            $study = $patient->studies()->portalVisible()->orderByDesc('study_date')->orderByDesc('id')->first();
            $token = ResultToken::issueFor($study, ResultToken::SELF_SERVICE_TTL_HOURS, ResultToken::CHANNEL_SELF_SERVICE);

            try {
                Mail::to($email)->send(new PortalAccessLinkMail($patient, $token->url(), $token->expires_at));

                AuditLog::create([
                    'user_id' => null,
                    'action' => 'PORTAL_LINK_SENT',
                    'patient_id' => $patient->id,
                    'study_id' => $study->id,
                    'model_type' => ResultToken::class,
                    'model_id' => $token->id,
                    'new_values' => [
                        'email' => $email,
                        'expires_at' => $token->expires_at->toIso8601String(),
                    ],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            } catch (\Throwable $e) {
                // Falla de SMTP: no romper la respuesta neutra ni filtrar existencia. La respuesta del servidor de
                // correo suele repetir el destinatario: solo clase, código y longitud (revisión del 23-nov).
                Log::error('Fallo al enviar magic-link del portal de resultados', [
                    'patient_id' => $patient->id,
                ] + \App\Support\ThirdPartyLog::exception($e));
            }
        }

        return redirect()->route('results.portal')->with(
            'status',
            'Si encontramos sus datos, en unos minutos recibirá un correo con su enlace de acceso. Revise también su bandeja de correo no deseado.'
        );
    }

    /**
     * Abre un enlace. NUNCA da acceso directo: deja el token "pendiente" y pide el 2º factor. El enlace es
     * de UN SOLO USO (portal.token_single_use): ya canjeado, solo la sesión que lo canjeó sigue en su
     * resultado; cualquier otra apertura se rechaza. Con el modo apagado, reabrirlo cierra la sesión previa
     * y vuelve a pedir el 2º factor.
     */
    public function accessByToken(Request $request, string $token): RedirectResponse
    {
        $resultToken = ResultToken::findByPlainToken($token);

        if (! $resultToken) {
            ResultPortalSession::forget();
            AuditLog::create([
                'user_id' => null,
                'action' => 'PATIENT_PORTAL_TOKEN_REJECTED',
                'new_values' => ['reason' => 'desconocido'],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return redirect()->route('results.portal')->with('error', 'El enlace de acceso no es válido. Puede solicitar uno nuevo aquí mismo con su correo registrado o en recepción.');
        }

        if (! $resultToken->isValid()) {
            ResultPortalSession::forget();
            $this->auditToken($request, 'PATIENT_PORTAL_TOKEN_REJECTED', $resultToken, ['reason' => $resultToken->state()]);

            return $this->rejectInvalid($resultToken);
        }

        // Un solo uso: ya canjeado. La sesión que lo canjeó sigue en su resultado; cualquier otra (otro
        // navegador, reenvío del enlace, captura del QR) ya no entra con él.
        if (! $resultToken->isRedeemable()) {
            if (ResultPortalSession::token()?->id === $resultToken->id) {
                return redirect()->route('results.dashboard');
            }
            ResultPortalSession::forget();
            $this->auditToken($request, 'PATIENT_PORTAL_TOKEN_REJECTED', $resultToken, ['reason' => 'usado']);

            return $this->rejectUsed();
        }

        // La unidad del estudio apagó el portal después de emitir el enlace.
        if (! $resultToken->study?->portalEnabled()) {
            ResultPortalSession::forget();
            $this->auditToken($request, 'PATIENT_PORTAL_TOKEN_REJECTED', $resultToken, ['reason' => 'sin_portal']);

            return redirect()->route('results.portal')->with('error', 'Este resultado no está disponible en línea. Pídelo en recepción.');
        }

        ResultPortalSession::startPending($resultToken);
        $this->auditToken($request, 'PATIENT_PORTAL_TOKEN_OPENED', $resultToken);

        return redirect()->route('results.verify');
    }

    /** Formulario del 2º factor (sin PHI del paciente). */
    public function verifyForm(): Response|RedirectResponse
    {
        $token = ResultPortalSession::pendingToken();
        if (! $token) {
            return redirect()->route('results.portal')->with('error', 'Abra de nuevo su enlace de acceso.');
        }
        if (! $token->isValid()) {
            ResultPortalSession::forgetPending();

            return $this->rejectInvalid($token);
        }
        if (! $token->isRedeemable()) {
            ResultPortalSession::forgetPending();

            return $this->rejectUsed();
        }

        return Inertia::render('ResultPortalVerify', [
            'error' => session('error'),
            'attemptsLeft' => $token->attemptsLeft(),
        ]);
    }

    /**
     * Valida la fecha de nacimiento contra el paciente del token. Los fallos se cuentan EN EL TOKEN
     * (base de datos): reabrir el enlace no reinicia el contador. Al 5º fallo el token se bloquea y
     * el paciente pasa al flujo de reemisión.
     */
    public function verify(Request $request): RedirectResponse
    {
        $token = ResultPortalSession::pendingToken();
        if (! $token) {
            return redirect()->route('results.portal')->with('error', 'Abra de nuevo su enlace de acceso.');
        }
        if (! $token->isValid()) {
            ResultPortalSession::forgetPending();

            return $this->rejectInvalid($token);
        }
        if (! $token->isRedeemable()) {
            ResultPortalSession::forgetPending();

            return $this->rejectUsed();
        }

        $data = $request->validate(['birth_date' => 'required|date']);

        $patient = Patient::findOrFail(Patient::currentIdFor((int) $token->study->patient_id));

        $expected = $patient->birth_date instanceof Carbon ? $patient->birth_date->format('Y-m-d') : (string) $patient->birth_date;
        $given = Carbon::parse($data['birth_date'])->format('Y-m-d');

        if (! hash_equals($expected, $given)) {
            $lockedNow = $token->registerFailedAttempt();
            $this->auditToken($request, 'PATIENT_PORTAL_2FA_FAILED', $token, ['failed_attempts' => $token->failed_attempts]);

            if ($token->isLocked()) {
                if ($lockedNow) {
                    $this->auditToken($request, 'PATIENT_PORTAL_TOKEN_LOCKED', $token);
                }
                ResultPortalSession::forgetPending();

                return redirect()->route('results.locked');
            }

            $left = $token->attemptsLeft();

            return redirect()->route('results.verify')->with('error', 'La fecha no coincide. Le '.($left === 1 ? 'queda 1 intento' : "quedan {$left} intentos").'.');
        }

        $firstUse = $token->used_at === null;
        // Sello atómico del canje: si otra sesión lo canjeó entre la apertura y este 2º factor, no entra.
        if (! $token->markAsUsed()) {
            ResultPortalSession::forgetPending();
            $this->auditToken($request, 'PATIENT_PORTAL_TOKEN_REJECTED', $token, ['reason' => 'usado']);

            return $this->rejectUsed();
        }
        $token->registerSuccessfulUse();
        ResultPortalSession::start($token, $patient->id);

        $this->auditToken($request, 'PATIENT_PORTAL_TOKEN_ACCESS', $token, [
            'first_use' => $firstUse,
            'use_count' => $token->use_count,
        ]);

        return redirect()->route('results.dashboard');
    }

    /** Enlace bloqueado tras 5 fallos del 2º factor: cómo pedir uno nuevo. Sin PHI. */
    public function locked(): Response
    {
        return Inertia::render('ResultPortalLocked', [
            'error' => session('error'),
            'status' => session('status'),
            'maxAttempts' => ResultToken::MAX_FAILED_ATTEMPTS,
        ]);
    }

    /** Pantalla del resultado del estudio del enlace (sesión de token). */
    public function dashboard(Request $request): Response|RedirectResponse
    {
        $token = ResultPortalSession::token();
        if (! $token) {
            return redirect()->route('results.portal')->with('error', 'Su sesión terminó. Abra de nuevo su enlace o escanee el código QR; le volveremos a pedir su fecha de nacimiento.');
        }

        if (! $token->study?->portalEnabled()) {
            ResultPortalSession::forget();

            return redirect()->route('results.portal')->with('error', 'Este resultado no está disponible en línea. Pídelo en recepción.');
        }

        return $this->renderResult($request, $token->study, 'token', $token);
    }

    /** Pantalla del resultado de un estudio para la cuenta del paciente (o el de la sesión de enlace). */
    public function show(Request $request, Study $study): Response|RedirectResponse
    {
        $via = PatientResultAccess::via($study);
        if ($via === null) {
            abort(403, 'No tiene autorización para ver este resultado.');
        }

        return $this->renderResult($request, $study, $via, $via === 'token' ? ResultPortalSession::token() : null);
    }

    public function logout(Request $request): RedirectResponse
    {
        ResultPortalSession::forget();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Cookie::queue(Cookie::forget(PacsViewerGrant::COOKIE));

        return redirect()->route('results.portal');
    }

    /**
     * PDF del resultado: en línea (`RESULT_PDF_VIEW`) o como descarga con ?descargar=1
     * (`RESULT_PDF_DOWNLOAD`). Lo ve el paciente (enlace: solo su estudio; cuenta: sus expedientes) o
     * un usuario de la clínica cuyo perfil lo permita (StudyPolicy::viewResults); el id es enumerable.
     */
    public function downloadPdf(Request $request, $studyId, InterpretationPdfService $pdfService, BiopsyResultPdfService $biopsyPdf)
    {
        $study = Study::findOrFail($studyId);

        $via = PatientResultAccess::via($study);
        $staff = Auth::guard('web')->user();
        if ($via === null && ($staff === null || $staff->cannot('viewResults', $study))) {
            abort(403, 'No tiene autorización para ver este reporte clínico.');
        }

        $download = $request->boolean('descargar');
        $action = $download ? 'RESULT_PDF_DOWNLOAD' : 'RESULT_PDF_VIEW';

        // Reportes aprobados vigentes: uno por servicio del estudio, todos en el mismo PDF.
        $reports = $pdfService->currentFor($study, approvedOnly: true);
        $interpretation = $reports->first();

        // Biopsias: sin interpretación, el resultado de biopsia firmado (nota + correlación).
        if (! $interpretation && $biopsyPdf->isReady($study)) {
            PatientResultAccess::audit($request, $action, $study, $via ?? 'staff', ['document' => 'biopsia']);
            $pdf = $biopsyPdf->build($study);

            return $download ? $pdf->download($biopsyPdf->filename($study)) : $pdf->stream($biopsyPdf->filename($study));
        }

        if (! $interpretation) {
            abort(404, 'No se ha publicado la interpretación de este estudio clínico.');
        }

        // El QR del PDF que baja una sesión de enlace no alarga el acceso: vence con el enlace que la abrió.
        $qrToken = $via === 'token'
            ? ResultToken::issueFor($study, ResultToken::DEFAULT_TTL_HOURS, ResultToken::CHANNEL_PDF, ResultPortalSession::token()?->expires_at)
            : null;
        $pdf = $pdfService->buildForStudy($study, $reports, false, $qrToken);

        PatientResultAccess::audit($request, $action, $study, $via ?? 'staff', ['interpretation_id' => $interpretation->id, 'interpretation_ids' => $reports->pluck('id')->all()]);

        $filename = $pdfService->filenameForStudy($study);

        return $download ? $pdf->download($filename) : $pdf->stream($filename);
    }

    /**
     * «Ver imágenes»: firma un enlace HMAC de ≤30 min atado a ESTE estudio y a esta sesión, y lo
     * manda al validador (/pacs/ver), que deja la cookie y abre el visor. Las credenciales de Orthanc
     * nunca salen del servidor.
     */
    public function images(Request $request, Study $study, PacsViewerGrant $grants): RedirectResponse
    {
        $via = PatientResultAccess::via($study);
        if ($via === null) {
            abort(403, 'No tiene autorización para ver estas imágenes.');
        }
        // Todos los StudyInstanceUID de ESTE estudio (una sesión DICOM puede venir partida) y nada más.
        $uids = $study->pacsUids();
        abort_if($uids === [], 404, 'Este estudio no tiene imágenes en el visor.');

        $grant = $grants->issue(
            $study->id,
            $uids[0],
            $request->session()->getId(),
            $via === 'token' ? (int) session('portal_token_id') : null,
            $uids,
        );

        PatientResultAccess::audit($request, 'RESULT_IMAGES_VIEW', $study, $via, ['grant_ttl' => $grants->ttl()]);

        return redirect()->route('pacs.viewer', ['t' => $grant]);
    }

    /**
     * Enlace tokenizado para compartir desde Interpretaciones (WhatsApp). Staff con permiso de ver
     * el resultado del estudio (StudyPolicy::viewResults) y que lo atiende (StudyAccess::canAttend: el que su
     * bandeja de Procedimientos le enseña). Mandar el resultado al paciente no es «ver»: el acceso temporal no
     * alcanza (revisión del 23-nov, hallazgo 2). El token en claro solo viaja dentro de la URL.
     */
    public function generateToken(Request $request, $studyId)
    {
        $study = Study::findOrFail($studyId);
        if (! Auth::guard('web')->check() || $request->user()->cannot('viewResults', $study)
            || ! \App\Support\StudyAccess::canAttend($request->user(), $study)) {
            return response()->json(['error' => 'No autorizado'], 403);
        }

        $token = ResultToken::issueFor($study, ResultToken::DEFAULT_TTL_HOURS, ResultToken::CHANNEL_WHATSAPP);

        return response()->json([
            'success' => true,
            'url' => $token->url(),
            'expires_at' => $token->expires_at->toIso8601String(),
        ]);
    }

    // ------------------------------------------------------------------ privados

    private function renderResult(Request $request, Study $study, string $via, ?ResultToken $token): Response
    {
        $study->loadMissing(['studyTypes:id,name', 'branch:id,name']);
        $patient = Patient::find(Patient::currentIdFor((int) $study->patient_id));
        $sanitizer = app(ClinicalHtmlSanitizer::class);

        $reports = Interpretation::where('study_id', $study->id)
            ->where('status', StudyStatus::APROBADO)
            ->where('is_current', true)
            ->with(['studyType:id,name', 'approver:id,name', 'user:id,name'])
            ->orderBy('id')
            ->get()
            ->map(fn (Interpretation $i) => [
                'id' => $i->id,
                'study_type' => $i->studyType?->name,
                'approved_at' => $i->approved_at?->toIso8601String(),
                'signed_by' => ($i->approver ?? $i->user)?->name,
                'tecnica' => $i->tecnica,
                'text_html' => $sanitizer->clean($i->text),
                'impresion' => $i->impresion,
                'diagnoses' => collect(is_array($i->diagnoses) ? $i->diagnoses : [])
                    ->map(fn ($d) => ['code' => $d['code'] ?? null, 'description' => $d['description'] ?? null])->values(),
            ]);

        $hasBiopsyResult = $reports->isEmpty() && app(BiopsyResultPdfService::class)->isReady($study);

        if ($reports->isNotEmpty()) {
            PatientResultAccess::audit($request, 'RESULT_REPORT_VIEW', $study, $via, ['interpretation_ids' => $reports->pluck('id')->all()]);
        }

        $sessionEnds = null;
        if ($token) {
            $byAge = Carbon::createFromTimestamp((int) session('portal_started_at'))->addMinutes((int) config('portal.token_session_minutes', 60));
            $sessionEnds = $byAge->lessThan($token->expires_at) ? $byAge : $token->expires_at;
        }

        return Inertia::render('ResultPortalDashboard', [
            'via' => $via,
            'patient' => ['id' => $patient?->id, 'full_name' => $patient?->fullName],
            'study' => [
                'id' => $study->id,
                'study_date' => $study->study_date?->toIso8601String(),
                'branch' => $study->branch?->name,
                'study_types' => $study->studyTypes->pluck('name')->values(),
                'has_report' => $reports->isNotEmpty() || $hasBiopsyResult,
                'has_biopsy_result' => $hasBiopsyResult,
            ],
            'reports' => $reports,
            'images' => [
                'pacs' => (bool) $study->pacs_study_uid && \App\Domain\Pacs\PacsEndpoint::configured(),
            ],
            'sessionEndsAt' => $sessionEnds?->toIso8601String(),
            'claimUntil' => $via === 'token' ? $token?->expires_at?->toIso8601String() : null,
            'hasAccount' => Auth::guard('patient')->check(),
        ]);
    }

    /** Enlace ya canjeado (un solo uso): cómo volver a ver el resultado. Sin PHI. */
    private function rejectUsed(): RedirectResponse
    {
        return redirect()->route('results.portal')->with('error', 'Este enlace ya se usó y es de un solo uso. Solicite uno nuevo aquí mismo con su correo registrado, entre con su cuenta o pídalo en recepción.');
    }

    private function rejectInvalid(ResultToken $token): RedirectResponse
    {
        return match ($token->state()) {
            'bloqueado' => redirect()->route('results.locked'),
            'revocado' => redirect()->route('results.portal')->with('error', 'La clínica desactivó este enlace. Solicite uno nuevo con su correo registrado o en recepción.'),
            default => redirect()->route('results.portal')->with('error', 'El enlace de acceso venció. Solicite uno nuevo aquí mismo con su correo registrado o en recepción.'),
        };
    }

    private function auditToken(Request $request, string $action, ResultToken $token, array $extra = []): void
    {
        AuditLog::create([
            'user_id' => null,
            'action' => $action,
            'patient_id' => $token->study?->patient_id,
            'study_id' => $token->study_id,
            'model_type' => ResultToken::class,
            'model_id' => $token->id,
            'new_values' => $extra ?: null,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}

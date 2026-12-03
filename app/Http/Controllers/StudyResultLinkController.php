<?php

namespace App\Http\Controllers;

use App\Enums\StudyStatus;
use App\Models\AuditLog;
use App\Models\ResultToken;
use App\Models\Study;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Enlaces del portal de un estudio, del lado del personal (recepción y administración):
 * estado de cada enlace emitido, reemisión, ficha impresa con QR y revocación. Es el respaldo de la
 * norma para quien no tiene correo o no tiene un enlace vigente (el paciente se identifica con INE en
 * recepción y el personal reemite). Todo queda en audit_log.
 *
 * El token en claro solo existe en la respuesta que lo emite (JSON o la ficha); nunca en la base ni
 * en la sesión.
 */
class StudyResultLinkController extends Controller
{
    public function index(Study $study): Response
    {
        $this->authorize('viewResults', $study);
        // Hemodiálisis (BM-20): la instalación no tiene portal de pacientes.
        abort_unless(\App\Enums\BranchModule::PORTAL->availableInInstance(), 404);
        $study->loadMissing(['patient', 'studyTypes:id,name']);

        $tokens = $study->resultTokens()
            ->with(['issuedBy:id,name', 'revokedBy:id,name'])
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (ResultToken $t) => [
                'id' => $t->id,
                'channel' => $t->channel,
                'state' => $t->state(),
                'created_at' => $t->created_at?->toIso8601String(),
                'expires_at' => $t->expires_at->toIso8601String(),
                'used_at' => $t->used_at?->toIso8601String(),
                'last_used_at' => $t->last_used_at?->toIso8601String(),
                'use_count' => $t->use_count,
                'failed_attempts' => $t->failed_attempts,
                'issued_by' => $t->issuedBy?->name,
                'revoked_at' => $t->revoked_at?->toIso8601String(),
                'revoked_by' => $t->revokedBy?->name,
                'revoke_reason' => $t->revoke_reason,
            ]);

        return Inertia::render('StudyResultLinks', [
            'study' => [
                'id' => $study->id,
                'study_date' => $study->study_date?->toIso8601String(),
                'patient_name' => $study->patient?->fullName,
                'patient_email' => $study->patient?->email,
                'study_types' => $study->studyTypes->pluck('name')->values(),
                'has_report' => $this->hasReport($study),
            ],
            'tokens' => $tokens,
            'canRevoke' => Auth::user()->can('editar'),
            'ttlHours' => ResultToken::DEFAULT_TTL_HOURS,
            // La ficha se abre con un formulario normal en otra pestaña (target _blank).
            'csrfToken' => csrf_token(),
        ]);
    }

    /** Reemite un enlace (72 h) y lo devuelve UNA vez para copiarlo o mandarlo por WhatsApp. */
    public function store(Request $request, Study $study): JsonResponse
    {
        $this->authorize('viewResults', $study);
        $data = $request->validate(['revoke_previous' => 'sometimes|boolean']);

        $token = $this->reissue($request, $study, ResultToken::CHANNEL_STAFF, (bool) ($data['revoke_previous'] ?? false), 'RESULT_TOKEN_REISSUED');

        return response()->json([
            'url' => $token->url(),
            'expires_at' => $token->expires_at->toIso8601String(),
            'patient_phone' => $study->patient?->phone_primary ?: $study->patient?->phone_secondary,
        ]);
    }

    /**
     * Ficha imprimible con QR para el paciente (recepción). Emite un enlace nuevo de 72 h; la ficha
     * explica que se pedirá la fecha de nacimiento y NO imprime credenciales ni la fecha.
     */
    public function ficha(Request $request, Study $study): HttpResponse
    {
        $this->authorize('viewResults', $study);
        $data = $request->validate(['revoke_previous' => 'sometimes|boolean']);

        $token = $this->reissue($request, $study, ResultToken::CHANNEL_FICHA, (bool) ($data['revoke_previous'] ?? false), 'RESULT_FICHA_PRINTED');
        $url = $token->url();
        $study->loadMissing(['patient', 'studyTypes:id,name', 'branch:id,name']);

        return response()
            ->view('result-ficha', [
                'study' => $study,
                'patient' => $study->patient,
                'url' => $url,
                'qrSvg' => $this->qrSvg($url),
                'expiresAt' => $token->expires_at,
                'portalHome' => \App\Support\PortalUrl::route('results.portal'),
                'doc' => \App\Support\Impresos\PrintBrand::for($study->branch),
            ])
            ->header('Cache-Control', 'no-store, private, max-age=0')
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function revoke(Request $request, Study $study, int $token): RedirectResponse
    {
        $this->authorize('viewResults', $study);
        $data = $request->validate(['reason' => 'nullable|string|max:255']);

        $resultToken = $study->resultTokens()->whereKey($token)->firstOrFail();
        if ($resultToken->isRevoked()) {
            return back()->with('success', 'El enlace ya estaba revocado.');
        }

        $resultToken->revoke(Auth::id(), $data['reason'] ?? null);
        $this->audit($request, 'RESULT_TOKEN_REVOKED', $study, $resultToken, ['reason' => $data['reason'] ?? null]);

        return back()->with('success', 'Enlace revocado: deja de abrir de inmediato, también en sesiones abiertas.');
    }

    public function revokeAll(Request $request, Study $study): RedirectResponse
    {
        $this->authorize('viewResults', $study);
        $data = $request->validate(['reason' => 'nullable|string|max:255']);

        $count = $this->revokeActive($request, $study, null, $data['reason'] ?? 'Revocación de todos los enlaces');

        return back()->with('success', $count === 1 ? 'Se revocó 1 enlace.' : "Se revocaron {$count} enlaces.");
    }

    // ------------------------------------------------------------------ privados

    private function reissue(Request $request, Study $study, string $channel, bool $revokePrevious, string $action): ResultToken
    {
        if (! $study->portalEnabled()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['error' => 'La unidad de este estudio no tiene portal de resultados: el enlace no se puede enviar.']);
        }
        $token = ResultToken::issueFor($study, ResultToken::DEFAULT_TTL_HOURS, $channel);

        $revoked = $revokePrevious ? $this->revokeActive($request, $study, $token->id, 'Reemisión en recepción') : 0;
        $this->audit($request, $action, $study, $token, ['channel' => $channel, 'revoked_previous' => $revoked]);

        return $token;
    }

    /** Revoca los enlaces activos del estudio (menos $exceptId) y deja cada uno en la bitácora. */
    private function revokeActive(Request $request, Study $study, ?int $exceptId, string $reason): int
    {
        $tokens = $study->resultTokens()->active()
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->get();

        foreach ($tokens as $t) {
            $t->revoke(Auth::id(), $reason);
            $this->audit($request, 'RESULT_TOKEN_REVOKED', $study, $t, ['reason' => $reason]);
        }

        return $tokens->count();
    }

    private function hasReport(Study $study): bool
    {
        return $study->interpretations()->where('status', StudyStatus::APROBADO)->where('is_current', true)->exists()
            || app(\App\Services\BiopsyResultPdfService::class)->isReady($study);
    }

    private function qrSvg(string $content): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle(240, 1), new SvgImageBackEnd())))->writeString($content);

        return preg_replace('/^<\?xml[^>]*>\s*/', '', $svg);
    }

    private function audit(Request $request, string $action, Study $study, ResultToken $token, array $extra = []): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $action,
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'model_type' => ResultToken::class,
            'model_id' => $token->id,
            'new_values' => array_filter($extra, fn ($v) => $v !== null),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}

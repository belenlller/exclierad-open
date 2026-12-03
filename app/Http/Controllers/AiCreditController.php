<?php

namespace App\Http\Controllers;

use App\Domain\Ai\Services\AiCreditService;
use App\Domain\Ai\Services\RechargeService;
use App\Domain\Ai\Services\StripeGateway;
use App\Models\AiRechargePackage;
use App\Models\AiUsageLog;
use App\Models\AiWalletTransaction;
use App\Enums\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Panel admin de créditos de IA: saldo, "resumen de uso de IA" (bitácora), consumo por función y por
 * usuario, paquetes y recarga (manual o Stripe). El monedero es global de la clínica.
 */
class AiCreditController extends Controller
{
    /** Solo ADMIN ve/gestiona el monedero (C-2: pendiente migrar a Policies/Gates). */
    private function authorizeAdmin(): void
    {
        abort_unless(Auth::user()?->role === UserRole::ADMIN, 403);
    }

    public function index(Request $request, AiCreditService $credits): Response
    {
        // Ver el panel: solo Admin (ver-creditos; el Capturista salió en BX-22).
        abort_unless(Auth::user()?->can('ver-creditos'), 403);
        $startDate = $request->input('start_date', now()->subDays(30)->toDateString());
        $endDate = $request->input('end_date', now()->toDateString());

        $logs = AiUsageLog::with(['aiModel:id,display_name', 'user:id,name', 'branch:id,name'])
            ->whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate)
            ->orderByDesc('created_at')
            ->limit(200)
            ->get();

        // Resumen del periodo (un solo paso sobre la colección ya cargada).
        $totals = [
            'calls' => $logs->count(),
            'errors' => $logs->where('is_error', true)->count(),
            'credits' => round((float) $logs->sum('credits_total'), 4),
            'cost_usd' => round((float) $logs->sum('cost_usd'), 6),
            'tokens' => (int) $logs->sum('total_tokens'),
        ];

        $byFeature = $logs->groupBy('feature')->map(fn ($g, $feature) => [
            'feature' => $feature,
            'calls' => $g->count(),
            'credits' => round((float) $g->sum('credits_total'), 4),
        ])->values();

        $byUser = $logs->whereNotNull('user_id')->groupBy('user_id')->map(fn ($g) => [
            'user' => $g->first()->user?->name ?? '—',
            'calls' => $g->count(),
            'credits' => round((float) $g->sum('credits_total'), 4),
        ])->values();

        return Inertia::render('AiCredits', [
            'balance' => $credits->balance(),
            'totals' => $totals,
            'byFeature' => $byFeature,
            'byUser' => $byUser,
            'packages' => AiRechargePackage::active()->get(),
            'recentRecharges' => AiWalletTransaction::with('user:id,name')
                ->whereIn('type', ['recharge', 'adjustment', 'bonus'])
                ->orderByDesc('created_at')->limit(20)->get(),
            'logs' => $logs->map(fn ($l) => [
                'id' => $l->id,
                'created_at' => $l->created_at->format('Y-m-d H:i'),
                'feature' => $l->feature,
                'model' => $l->aiModel?->display_name,
                'user' => $l->user?->name,
                'branch' => $l->branch?->name,
                'tokens' => $l->total_tokens,
                'credits' => (float) $l->credits_total,
                'context' => $l->context,
                'is_error' => $l->is_error,
            ]),
            'stripeEnabled' => ! empty(config('services.stripe.secret')),
            'stripeKey' => config('services.stripe.key'),
            'filters' => ['start_date' => $startDate, 'end_date' => $endDate],
        ]);
    }

    /** Recarga manual: el admin acredita créditos al monedero global. */
    public function rechargeManual(Request $request, RechargeService $recharges): RedirectResponse
    {
        $this->authorizeAdmin();
        $data = $request->validate([
            'credits' => ['required', 'numeric', 'min:0.01'],
            'amount_mxn' => ['nullable', 'numeric', 'min:0'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $recharges->recordManual(
            credits: (float) $data['credits'],
            amountMxn: (float) ($data['amount_mxn'] ?? 0),
            userId: Auth::id(),
            reference: $data['reason'] ?? 'Recarga manual',
        );

        return redirect()->back()->with('success', 'Créditos acreditados al monedero de la clínica.');
    }

    /** Crea un PaymentIntent de Stripe para un paquete y devuelve el client_secret al frontend. */
    public function createStripeIntent(Request $request, StripeGateway $stripe, RechargeService $recharges): JsonResponse
    {
        $this->authorizeAdmin();
        if (! $stripe->enabled()) {
            return response()->json(['error' => 'Stripe no está configurado.'], 422);
        }

        $data = $request->validate(['package_id' => ['required', 'exists:ai_recharge_packages,id']]);
        $package = AiRechargePackage::findOrFail($data['package_id']);

        $intent = $stripe->createPaymentIntent($package);
        $recharges->startStripe($package, Auth::id(), $intent['id']);

        return response()->json(['client_secret' => $intent['client_secret']]);
    }

    /** Webhook de Stripe (ruta pública, sin auth ni CSRF). Completa la recarga al confirmar el pago. */
    public function stripeWebhook(Request $request, StripeGateway $stripe, RechargeService $recharges): JsonResponse
    {
        $payload = $request->getContent();
        if (! $stripe->verifyWebhookSignature($payload, $request->header('Stripe-Signature'))) {
            return response()->json(['error' => 'Firma inválida.'], 400);
        }

        $event = json_decode($payload, true);
        if (($event['type'] ?? null) === 'payment_intent.succeeded') {
            $intentId = $event['data']['object']['id'] ?? null;
            if ($intentId) {
                $recharges->completeFromStripe($intentId);
            }
        }

        return response()->json(['received' => true]);
    }
}

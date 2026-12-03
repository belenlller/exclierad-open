<?php

namespace App\Domain\Ai\Services;

use App\Models\AiRecharge;
use App\Models\AiRechargePackage;
use Illuminate\Support\Facades\DB;

/**
 * Alta de recargas de créditos de IA al monedero GLOBAL de la clínica. Soporta:
 *  - manual: el admin acredita créditos a mano (queda 'completed' al instante).
 *  - stripe: se crea una recarga 'pending'; el webhook la completa al confirmar el pago.
 */
class RechargeService
{
    public function __construct(private readonly AiCreditService $credits) {}

    /** Recarga manual (admin). Crea la recarga completada y acredita el monedero en una transacción. */
    public function recordManual(float $credits, float $amountMxn, ?int $userId, string $reference = 'manual'): AiRecharge
    {
        return DB::transaction(function () use ($credits, $amountMxn, $userId, $reference) {
            $recharge = AiRecharge::create([
                'user_id' => $userId,
                'credits' => $credits,
                'amount_mxn' => $amountMxn,
                'payment_method' => 'manual',
                'payment_reference' => $reference,
                'status' => 'completed',
            ]);

            $this->credits->recharge($credits, $recharge, $userId);

            return $recharge;
        });
    }

    /** Crea una recarga 'pending' asociada a un paquete (la completará el webhook de Stripe). */
    public function startStripe(AiRechargePackage $package, ?int $userId, string $paymentIntentId): AiRecharge
    {
        return AiRecharge::create([
            'user_id' => $userId,
            'ai_recharge_package_id' => $package->id,
            'credits' => $package->credits,
            'amount_mxn' => $package->price_mxn,
            'payment_method' => 'stripe',
            'payment_reference' => $paymentIntentId,
            'status' => 'pending',
        ]);
    }

    /** Completa una recarga pendiente de Stripe (idempotente: si ya está completada, no hace nada). */
    public function completeFromStripe(string $paymentIntentId): void
    {
        DB::transaction(function () use ($paymentIntentId) {
            $recharge = AiRecharge::where('payment_reference', $paymentIntentId)
                ->where('payment_method', 'stripe')
                ->lockForUpdate()
                ->first();

            if (! $recharge || $recharge->isCompleted()) {
                return;
            }

            $recharge->update(['status' => 'completed']);
            $this->credits->recharge((float) $recharge->credits, $recharge, $recharge->user_id);
        });
    }
}

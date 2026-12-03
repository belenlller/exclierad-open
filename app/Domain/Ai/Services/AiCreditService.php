<?php

namespace App\Domain\Ai\Services;

use App\Models\AiModel;
use App\Models\AiRecharge;
use App\Models\AiUsageLog;
use App\Models\AiWallet;
use App\Models\AiWalletTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Manejo del monedero GLOBAL de créditos de IA de la clínica. Portado de Exclie (AiCreditService),
 * adaptado a un solo monedero (branch_id = NULL) en vez de uno por usuario.
 *
 * Toda mutación de saldo va dentro de una transacción con lockForUpdate para evitar carreras.
 */
class AiCreditService
{
    /** Devuelve (creando si hace falta) el monedero global de la clínica. */
    public function clinicWallet(): AiWallet
    {
        return AiWallet::firstOrCreate(
            ['branch_id' => null],
            ['balance' => 0, 'grace_limit' => 0],
        );
    }

    public function hasBalance(): bool
    {
        return $this->clinicWallet()->hasBalance();
    }

    public function balance(): float
    {
        return (float) $this->clinicWallet()->balance;
    }

    /**
     * Registra una llamada de IA y descuenta créditos del monedero global.
     * Crea SIEMPRE el AiUsageLog (también en error). Solo cobra si no hubo error y hay créditos > 0.
     */
    public function chargeUsage(
        AiModel $aiModel,
        int $inputTokens,
        int $outputTokens,
        string $feature,
        ?int $userId = null,
        ?int $branchId = null,
        ?string $context = null,
        ?int $responseMs = null,
        bool $isError = false,
    ): AiUsageLog {
        $creditsInput = $aiModel->creditsForInput($inputTokens);
        $creditsOutput = $aiModel->creditsForOutput($outputTokens);
        $totalCredits = $creditsInput + $creditsOutput;
        $costUsd = $aiModel->costUsd($inputTokens, $outputTokens);

        return DB::transaction(function () use (
            $aiModel, $inputTokens, $outputTokens, $creditsInput, $creditsOutput,
            $totalCredits, $costUsd, $feature, $userId, $branchId, $context, $responseMs, $isError,
        ) {
            // Bloquear el monedero global para evitar carreras en cobros concurrentes.
            $base = $this->clinicWallet();
            $wallet = AiWallet::where('id', $base->id)->lockForUpdate()->first();

            $usageLog = AiUsageLog::create([
                'user_id' => $userId,
                'branch_id' => $branchId,
                'ai_model_id' => $aiModel->id,
                'feature' => $feature,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'credits_input' => $creditsInput,
                'credits_output' => $creditsOutput,
                'cost_usd' => $costUsd,
                'context' => $context,
                'response_ms' => $responseMs,
                'is_error' => $isError,
            ]);

            if (! $isError && $totalCredits > 0) {
                $wallet->balance = (float) $wallet->balance - $totalCredits;
                $wallet->save();

                AiWalletTransaction::create([
                    'ai_wallet_id' => $wallet->id,
                    'user_id' => $userId,
                    'type' => 'usage',
                    'amount' => -$totalCredits,
                    'balance_after' => $wallet->balance,
                    'description' => "Uso: {$feature} ({$aiModel->display_name})",
                    'reference_type' => AiUsageLog::class,
                    'reference_id' => $usageLog->id,
                ]);
            }

            Log::info('AI credits charged', [
                'model' => $aiModel->slug,
                'feature' => $feature,
                'user_id' => $userId,
                'credits' => $totalCredits,
                'balance' => $wallet->balance,
                'is_error' => $isError,
            ]);

            return $usageLog;
        }, attempts: 3);
    }

    /** Acredita créditos al monedero (recarga Stripe o manual completada). */
    public function recharge(float $credits, AiRecharge $recharge, ?int $userId = null): AiWalletTransaction
    {
        return $this->credit('recharge', $credits, "Recarga: {$credits} créditos", $recharge, $userId);
    }

    /** Ajuste administrativo (positivo o negativo). */
    public function adjust(float $credits, string $reason, ?int $userId = null): AiWalletTransaction
    {
        return $this->credit('adjustment', $credits, "Ajuste: {$reason}", null, $userId);
    }

    /** Créditos de cortesía. */
    public function grantBonus(float $credits, string $reason, ?int $userId = null): AiWalletTransaction
    {
        return $this->credit('bonus', $credits, "Bono: {$reason}", null, $userId);
    }

    /**
     * Movimiento genérico que cambia el saldo y registra la transacción, con lock.
     * $amount positivo o negativo; $reference opcional para la relación polimórfica.
     */
    private function credit(string $type, float $amount, string $description, $reference = null, ?int $userId = null): AiWalletTransaction
    {
        return DB::transaction(function () use ($type, $amount, $description, $reference, $userId) {
            $base = $this->clinicWallet();
            $wallet = AiWallet::where('id', $base->id)->lockForUpdate()->first();

            $wallet->balance = (float) $wallet->balance + $amount;
            $wallet->save();

            return AiWalletTransaction::create([
                'ai_wallet_id' => $wallet->id,
                'user_id' => $userId,
                'type' => $type,
                'amount' => $amount,
                'balance_after' => $wallet->balance,
                'description' => $description,
                'reference_type' => $reference ? $reference::class : null,
                'reference_id' => $reference?->id,
            ]);
        }, attempts: 3);
    }
}

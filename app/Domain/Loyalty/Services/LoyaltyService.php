<?php

namespace App\Domain\Loyalty\Services;

use App\Models\AuditLog;
use App\Models\LoyaltyCard;
use App\Models\LoyaltyPointMovement;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\StudyType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * TARJETA DE CLIENTE FRECUENTE — fuente única de las reglas del programa de puntos.
 *
 *  · La tarjeta es de la PERSONA y se liga por EXPEDIENTE (patient_id), nunca por nombre.
 *  · Solo acumula y canjea **Público en General** (los convenios no).
 *  · **1 punto = $1** (`POINT_VALUE`).
 *  · El % vive en el CATÁLOGO, por servicio (`study_types.points_percent`). Un cobro que mezcla
 *    servicios con % distintos se pondera solo: los puntos se calculan línea por línea.
 *  · Se acumula sobre lo REALMENTE COBRADO con IVA (`ACCRUAL_TAX_FACTOR`): sin la parte pagada con
 *    puntos ni con cortesía. Un cobro 100 % con puntos acumula 0. El canje es una FORMA DE PAGO;
 *    en el CFDI es descuento.
 *  · El canje va a "no cobrado" en el corte (CorteService::NOT_COLLECTED_METHODS).
 *  · **Canje antes que acumulación**: los puntos de este ticket no financian su propio canje.
 *  · El saldo NUNCA se cachea (SUM de movimientos con signo) y NUNCA queda negativo: la UI topa,
 *    pero la autoridad es el servidor, que valida antes de crear nada.
 *  · Los movimientos no se borran: se reversan.
 */
final class LoyaltyService
{
    /** 1 punto = 1 peso. Toda conversión puntos ↔ pesos pasa por aquí. */
    public const POINT_VALUE = 1.0;

    /**
     * BASE DE ACUMULACIÓN — el ÚNICO lugar donde se decide si los puntos se calculan sobre el
     * precio CON IVA o sin él. Hoy 1.16: sobre lo cobrado con IVA. Para acumular sin IVA basta
     * cambiarla a 1.0; nada más depende de ese supuesto.
     */
    public const ACCRUAL_TAX_FACTOR = 1.16;

    /** % que se asume si el servicio no lo trae. */
    public const DEFAULT_POINTS_PERCENT = 2.0;

    /** Tope de un ajuste manual (en puntos, positivo o negativo). */
    public const MAX_MANUAL_ADJUSTMENT = 500.0;

    private ?Payer $publicPayer = null;

    private bool $publicPayerResolved = false;

    // ───────────────────────────── quién acumula ─────────────────────────────

    /**
     * El convenio "Público en General" (lo garantiza BillingCatalogSeeder). Se busca por nombre,
     * con y sin acento, porque el id no es estable entre instalaciones.
     */
    /** ¿La instancia usa la tarjeta de cliente frecuente? (config/features.php → cliente_frecuente) */
    public static function enabled(): bool
    {
        return (bool) config('features.cliente_frecuente', true);
    }

    public function publicPayer(): ?Payer
    {
        if (! $this->publicPayerResolved) {
            $this->publicPayer = Payer::query()
                ->where(fn ($q) => $q->where('name', 'like', '%Público en General%')
                    ->orWhere('name', 'like', '%Publico en General%'))
                ->orderBy('id')
                ->first();
            $this->publicPayerResolved = true;
        }

        return $this->publicPayer;
    }

    public function payerAccrues(?int $payerId): bool
    {
        $public = $this->publicPayer();

        return $public !== null && $payerId !== null && (int) $payerId === (int) $public->id;
    }

    /**
     * Paciente del programa para un ticket: un solo paciente y todos sus estudios de Público en
     * General. Un ticket que mezcla pacientes o convenios no tiene a quién acumular.
     *
     * @param  Collection<int, \App\Models\Study>  $studies
     */
    public function eligiblePatient(Collection $studies): ?Patient
    {
        // Con el programa apagado en la instancia no hay a quién acumular ni canjear (BM-07).
        if (! self::enabled() || $studies->isEmpty() || $studies->pluck('patient_id')->unique()->count() !== 1) {
            return null;
        }
        if (! $studies->every(fn ($s) => $this->payerAccrues($s->payer_id))) {
            return null;
        }

        return $studies->first()->patient ?? Patient::find($studies->first()->patient_id);
    }

    // ──────────────────────────── cuánto acumula ─────────────────────────────

    public function accrualBase(float $amountWithoutTax): float
    {
        return $amountWithoutTax * self::ACCRUAL_TAX_FACTOR;
    }

    /**
     * Puntos de un cobro, servicio por servicio (así se pondera un mixto de % distintos).
     *
     * @param  list<array{study_type_id:int|null, amount:float}>  $lines  importes s/IVA ya con el
     *                                                                     descuento prorrateado
     */
    public function pointsForLines(array $lines): float
    {
        $ids = collect($lines)->pluck('study_type_id')->filter()->unique()->all();
        $percents = $ids ? StudyType::whereIn('id', $ids)->pluck('points_percent', 'id') : collect();

        $points = 0.0;
        foreach ($lines as $line) {
            $percent = (float) ($percents[$line['study_type_id']] ?? self::DEFAULT_POINTS_PERCENT);
            if ($percent <= 0) {
                continue; // servicio en 0 %: no da puntos
            }
            $points += $this->accrualBase((float) $line['amount']) * ($percent / 100.0);
        }

        return round($points, 2);
    }

    // ──────────────────────────────── tarjeta ────────────────────────────────

    /**
     * @param  bool  $lock  bloquea la fila (dentro de la transacción del cobro) para que dos
     *                      canjes simultáneos no gasten el mismo saldo
     */
    public function cardFor(Patient|int $patient, bool $lock = false): ?LoyaltyCard
    {
        return LoyaltyCard::where('patient_id', $patient instanceof Patient ? $patient->id : $patient)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();
    }

    /** La tarjeta del paciente, creándola si no existe (ALTA IMPLÍCITA al primer movimiento). */
    public function ensureCard(Patient|int $patient, string $origin = 'caja'): LoyaltyCard
    {
        $patientId = $patient instanceof Patient ? $patient->id : $patient;

        if ($card = LoyaltyCard::where('patient_id', $patientId)->first()) {
            return $card;
        }

        $card = LoyaltyCard::create([
            'patient_id' => $patientId,
            'active' => true,
            'issued_on' => Carbon::today(),
            'origin' => $origin,
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'LOYALTY_CARD_CREATE',
            'patient_id' => $patientId,
            'model_type' => LoyaltyCard::class,
            'model_id' => $card->id,
            'description' => "Tarjeta de cliente frecuente #{$card->id} dada de alta para el expediente #{$patientId} (origen: {$origin})",
        ]);

        return $card;
    }

    public function balanceFor(Patient|int $patient): float
    {
        return $this->cardFor($patient)?->balance() ?? 0.0;
    }

    /**
     * Saldos de varios pacientes en una consulta (tarjetas activas).
     *
     * @param  int[]  $patientIds
     * @return array<int, float> patient_id => saldo
     */
    public function balancesFor(array $patientIds): array
    {
        if (! $patientIds) {
            return [];
        }

        return LoyaltyCard::query()
            ->whereIn('loyalty_cards.patient_id', $patientIds)
            ->where('loyalty_cards.active', true)
            ->leftJoin('loyalty_point_movements', 'loyalty_point_movements.loyalty_card_id', '=', 'loyalty_cards.id')
            ->groupBy('loyalty_cards.patient_id')
            ->selectRaw('loyalty_cards.patient_id, COALESCE(SUM(loyalty_point_movements.points), 0) as balance')
            ->pluck('balance', 'patient_id')
            ->map(fn ($b) => round((float) $b, 2))
            ->all();
    }

    public function markPrinted(LoyaltyCard $card): LoyaltyCard
    {
        $card->forceFill(['printed_at' => Carbon::now(), 'printed_by' => Auth::id()])->save();

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'LOYALTY_CARD_PRINTED',
            'patient_id' => $card->patient_id,
            'model_type' => LoyaltyCard::class,
            'model_id' => $card->id,
            'description' => "Tarjeta de cliente frecuente #{$card->id} marcada como impresa (expediente #{$card->patient_id})",
        ]);

        return $card;
    }

    // ────────────────────────────── movimientos ──────────────────────────────

    public function accrue(LoyaltyCard $card, float $points, string $concept, ?int $paymentId = null, ?string $reference = null): ?LoyaltyPointMovement
    {
        $points = round($points, 2);
        if ($points <= 0) {
            return null;
        }

        return $this->record($card, LoyaltyPointMovement::TYPE_EARN, $points, $concept, 'pos', $paymentId, $reference);
    }

    /** Canjea puntos. Rechaza (excepción) si no alcanza el saldo: el cobro entero se revierte. */
    public function redeem(LoyaltyCard $card, float $points, string $concept, ?int $paymentId = null, ?string $reference = null): LoyaltyPointMovement
    {
        $points = round($points, 2);
        if ($points <= 0) {
            throw new RuntimeException('El canje de puntos debe ser mayor a cero.');
        }
        $this->assertCanRedeem($card, $points);

        return $this->record($card, LoyaltyPointMovement::TYPE_REDEEM, -$points, $concept, 'pos', $paymentId, $reference);
    }

    /**
     * Validación del canje: se llama ANTES de crear nada (para rechazar el cobro entero) y otra
     * vez dentro de redeem(): el saldo no queda negativo ni por otro camino.
     */
    public function assertCanRedeem(LoyaltyCard $card, float $points): void
    {
        if (! $card->active) {
            throw new RuntimeException('La tarjeta de cliente frecuente del paciente está inactiva; no se pueden canjear puntos.');
        }
        $balance = $card->balance();
        if (round($points, 2) > round($balance, 2) + 0.0001) {
            throw new RuntimeException('Saldo de puntos insuficiente: la tarjeta tiene '.number_format($balance, 2)
                .' pts y se intentan canjear '.number_format($points, 2).' pts. El cobro NO se registró.');
        }
    }

    /**
     * Ajuste manual (administración de tarjetas): tope de ±MAX_MANUAL_ADJUSTMENT, motivo
     * obligatorio y nunca saldo negativo. Alta implícita de la tarjeta si no existe.
     */
    public function adjust(Patient|int $patient, float $points, string $reason): LoyaltyPointMovement
    {
        $points = round($points, 2);
        $reason = trim($reason);
        if ($points == 0.0) {
            throw new RuntimeException('El ajuste debe ser distinto de cero.');
        }
        if (abs($points) > self::MAX_MANUAL_ADJUSTMENT) {
            throw new RuntimeException('Un ajuste manual no puede pasar de '.number_format(self::MAX_MANUAL_ADJUSTMENT, 0).' puntos.');
        }
        if ($reason === '') {
            throw new RuntimeException('El ajuste manual necesita un motivo.');
        }

        $card = $this->ensureCard($patient, 'ajuste');
        if ($points < 0 && round(-$points, 2) > round($card->balance(), 2) + 0.0001) {
            throw new RuntimeException('El ajuste dejaría el saldo negativo (saldo actual '.number_format($card->balance(), 2).' pts).');
        }

        return $this->record($card, LoyaltyPointMovement::TYPE_ADJUST, $points, 'Ajuste manual', 'ajuste', null, null, $reason);
    }

    /**
     * Ajuste por UNIFICACIÓN de expedientes (LoyaltyMergeParticipant): pasa puntos de una tarjeta
     * a otra con movimientos de ajuste con signo. Sin el tope del ajuste manual (son los puntos que
     * el paciente ya tenía), pero el saldo nunca queda negativo.
     */
    public function mergeAdjustment(LoyaltyCard $card, float $points, string $concept, string $reason): LoyaltyPointMovement
    {
        $points = round($points, 2);
        if ($points < 0 && round(-$points, 2) > round($card->balance(), 2) + 0.0001) {
            throw new RuntimeException('El ajuste por unificación dejaría negativo el saldo de la tarjeta #'.$card->id.'.');
        }

        return $this->record($card, LoyaltyPointMovement::TYPE_ADJUST, $points, $concept, 'unificacion', null, null, $reason);
    }

    /** Reversa un movimiento con otro de signo contrario (nunca se borra). */
    public function reverse(LoyaltyPointMovement $movement, string $reason): LoyaltyPointMovement
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new RuntimeException('El reverso necesita un motivo.');
        }
        if ($movement->type === LoyaltyPointMovement::TYPE_REVERSAL) {
            throw new RuntimeException('Un reverso no se reversa: registra un ajuste.');
        }
        if (LoyaltyPointMovement::where('reverses_id', $movement->id)->exists()) {
            throw new RuntimeException('Ese movimiento ya fue reversado.');
        }

        $card = $movement->card;
        $points = round(-(float) $movement->points, 2);
        if ($points < 0 && round(-$points, 2) > round($card->balance(), 2) + 0.0001) {
            throw new RuntimeException('El reverso dejaría el saldo negativo: esos puntos ya se usaron.');
        }

        return $this->record($card, LoyaltyPointMovement::TYPE_REVERSAL, $points, 'Reverso del movimiento #'.$movement->id,
            'reverso', $movement->payment_id, $movement->reference, $reason, $movement->id);
    }

    private function record(LoyaltyCard $card, string $type, float $points, string $concept, string $origin,
        ?int $paymentId = null, ?string $reference = null, ?string $reason = null, ?int $reversesId = null): LoyaltyPointMovement
    {
        $movement = LoyaltyPointMovement::create([
            'loyalty_card_id' => $card->id,
            'type' => $type,
            'points' => $points,
            'occurred_on' => Carbon::today(),
            'payment_id' => $paymentId,
            'user_id' => Auth::id(),
            'concept' => mb_substr($concept, 0, 255),
            'origin' => $origin,
            'reference' => $reference ? mb_substr($reference, 0, 40) : null,
            'reason' => $reason ? mb_substr($reason, 0, 255) : null,
            'reverses_id' => $reversesId,
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'LOYALTY_'.strtoupper(match ($type) {
                LoyaltyPointMovement::TYPE_EARN => 'accrue',
                LoyaltyPointMovement::TYPE_REDEEM => 'redeem',
                LoyaltyPointMovement::TYPE_ADJUST => 'adjust',
                default => 'reverse',
            }),
            'patient_id' => $card->patient_id,
            'model_type' => LoyaltyPointMovement::class,
            'model_id' => $movement->id,
            'description' => sprintf(
                'Cliente frecuente: %s%s pts (%s) al expediente #%d%s. Saldo: %s.%s',
                $points > 0 ? '+' : '',
                number_format($points, 2),
                LoyaltyPointMovement::typeLabel($type),
                $card->patient_id,
                $paymentId ? " · cobro #{$paymentId}" : '',
                number_format($card->balance(), 2),
                $reason ? " Motivo: {$reason}" : '',
            ),
            'new_values' => ['loyalty_card_id' => $card->id, 'points' => $points, 'payment_id' => $paymentId],
        ]);

        return $movement;
    }

    // ───────────────────────────── estado de cuenta ──────────────────────────

    /**
     * Estado de cuenta con SALDO CORRIENTE (orden cronológico); se entrega del más reciente al
     * más antiguo. El último saldo cuadra con balanceFor().
     *
     * @return array{card: array<string,mixed>|null, movements: list<array<string,mixed>>, balance: float}
     */
    public function statementFor(Patient|int $patient): array
    {
        $card = $this->cardFor($patient);
        if (! $card) {
            return ['card' => null, 'movements' => [], 'balance' => 0.0];
        }

        $running = 0.0;
        $movements = $card->movements()->with(['user:id,name', 'payment:id,receipt_folio'])
            ->orderBy('id')->get()
            ->map(function (LoyaltyPointMovement $m) use (&$running) {
                $points = round((float) $m->points, 2);
                $running = round($running + $points, 2);

                return [
                    'id' => $m->id,
                    'date' => $m->occurred_on?->toDateString() ?? $m->created_at?->toDateString(),
                    'type' => $m->type,
                    'type_label' => LoyaltyPointMovement::typeLabel($m->type),
                    'concept' => $m->concept ?? '—',
                    'reason' => $m->reason,
                    'points' => $points,
                    'balance' => $running,
                    'payment_id' => $m->payment_id,
                    'receipt_folio' => $m->payment?->receipt_folio,
                    'reverses_id' => $m->reverses_id,
                    'user' => $m->user->name ?? '—',
                ];
            })->all();

        return [
            'card' => [
                'id' => $card->id,
                'active' => $card->active,
                'issued_on' => $card->issued_on?->toDateString(),
                'origin' => $card->origin,
                'printed_at' => $card->printed_at?->format('Y-m-d H:i'),
            ],
            'movements' => array_reverse($movements),
            'balance' => $running,
        ];
    }

    /**
     * Pagado con puntos / ganados / saldo de UN cobro (lo que imprime el recibo). El saldo es el
     * que había al terminar ese cobro: una reimpresión no contradice al papel original.
     *
     * @return array{earned: float, redeemed: float, balance: float, has: bool}
     */
    public function summaryForPayment(int $paymentId): array
    {
        $movements = LoyaltyPointMovement::where('payment_id', $paymentId)
            ->whereIn('type', [LoyaltyPointMovement::TYPE_EARN, LoyaltyPointMovement::TYPE_REDEEM])
            ->orderBy('id')->get();

        if ($movements->isEmpty()) {
            return ['earned' => 0.0, 'redeemed' => 0.0, 'balance' => 0.0, 'has' => false];
        }

        $balance = (float) LoyaltyPointMovement::where('loyalty_card_id', $movements->first()->loyalty_card_id)
            ->where('id', '<=', $movements->max('id'))
            ->sum('points');

        return [
            'earned' => round((float) $movements->where('type', LoyaltyPointMovement::TYPE_EARN)->sum('points'), 2),
            'redeemed' => round(abs((float) $movements->where('type', LoyaltyPointMovement::TYPE_REDEEM)->sum('points')), 2),
            'balance' => round($balance, 2),
            'has' => true,
        ];
    }
}

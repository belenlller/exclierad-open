<?php

namespace App\Domain\Billing\Services;

use App\Domain\Loyalty\Services\LoyaltyService;
use App\Domain\Reports\CashCutService;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\IncomeEntry;
use App\Models\Invoice;
use App\Models\LoyaltyPointMovement;
use App\Models\Payment;
use App\Models\PaymentChangeLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * CANCELAR UN COBRO (P1 de caja). El cobro NO se borra: queda marcado como cancelado con motivo,
 * quién lo pidió y qué supervisor lo autorizó, y todo va a la bitácora (payment_change_logs y
 * audit_log, ambas append-only).
 *
 * Efectos:
 *  - No suma en el corte ni en los reportes (se lista aparte, como los simulacros).
 *  - Su estudio vuelve a quedar pendiente de pago y se puede cobrar de nuevo (Study::payments()).
 *  - Finanzas: un ingreso NEGATIVO por lo que se había registrado (el ingreso original se queda).
 *  - Cliente frecuente: se reversan el canje y la acumulación de ese cobro.
 *
 * Quién (el PIN identifica, el rol autoriza):
 *  - Corte ABIERTO: lo pide el cajero que cobró o un supervisor (`supervisar-caja`). Si quien lo
 *    pide no es supervisor, lo autoriza un supervisor con su PIN; intentos fallidos con freno y
 *    en audit_log.
 *  - Corte CERRADO: solo un Administrador (igual que corregir un cobro de un corte cerrado). El
 *    corte cerrado no se edita: la cancelación queda en la bitácora "después del cierre" y el corte
 *    la marca en Revisar.
 *  - No se cancela un cobro con factura (CFDI) viva: primero se cancela la factura.
 */
final class PaymentCancellationService
{
    /** Intentos de PIN de supervisor fallidos permitidos por usuario antes de frenar (15 min). */
    public const PIN_MAX_ATTEMPTS = 5;

    private const PIN_DECAY_SECONDS = 900;

    public function __construct(
        private readonly CashCutService $cuts,
        private readonly LoyaltyService $loyalty,
    ) {}

    /**
     * @throws AuthorizationException quien lo pide no puede cancelar este cobro
     * @throws ValidationException motivo, PIN o estado del cobro que no lo permiten
     */
    public function cancel(Payment $payment, User $by, string $reason, ?string $supervisorPin = null,
        ?string $ip = null, ?string $userAgent = null): Payment
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['reason' => 'Escribe el motivo de la cancelación.']);
        }
        if ($payment->isCancelled()) {
            throw ValidationException::withMessages(['error' => 'Ese cobro ya está cancelado.']);
        }

        $payment->loadMissing(['studies:id', 'collectedBy:id,name']);
        $cut = $this->cuts->cutForPayment($payment);
        $authorizer = $this->authorizer($payment, $by, $cut !== null, $supervisorPin, $ip, $userAgent);

        $invoice = $payment->invoices()->where('status', '!=', Invoice::STATUS_CANCELED)->first();
        if ($invoice) {
            throw ValidationException::withMessages(['error' => $invoice->status === Invoice::STATUS_STAMPED
                ? 'Este cobro tiene una factura (CFDI) timbrada: cancela primero la factura en Facturación.'
                : 'Este cobro está ligado a una factura en trámite: cancélala primero en Facturación.']);
        }

        DB::transaction(function () use ($payment, $by, $authorizer, $reason, $cut, $ip, $userAgent) {
            $locked = Payment::whereKey($payment->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->isCancelled()) {
                throw ValidationException::withMessages(['error' => 'Ese cobro ya está cancelado.']);
            }

            $this->reverseLoyalty($payment, $reason);

            $payment->forceFill([
                'cancelled_at' => Carbon::now(),
                'cancelled_by' => $by->id,
                'cancel_reason' => mb_substr($reason, 0, 255),
                'cancel_authorized_by' => $authorizer->id,
            ])->save();

            // Finanzas: el ingreso registrado se compensa con uno negativo (nada se borra).
            $income = round((float) IncomeEntry::where('payment_id', $payment->id)->sum('amount'), 2);
            if ($income > 0) {
                IncomeEntry::create([
                    'payment_id' => $payment->id,
                    'branch_id' => $payment->branch_id,
                    'user_id' => $by->id,
                    'amount' => -$income,
                    'concept' => mb_substr("Cancelación del cobro #{$payment->id} (nota {$payment->receipt_folio}): {$reason}", 0, 500),
                    'type' => 3, // mismo código que el cobro POS: el par suma cero
                    'entry_date' => Carbon::now(),
                ]);
            }

            PaymentChangeLog::create([
                'payment_id' => $payment->id,
                'user_id' => $by->id,
                'cash_cut_id' => $cut?->id,
                'field' => 'estado',
                'old_value' => 'vigente',
                'new_value' => 'cancelado'.($authorizer->id !== $by->id ? " (autorizó {$authorizer->name})" : ''),
                'reason' => mb_substr($reason, 0, 255),
                'after_close' => $cut !== null,
                'ip_address' => $ip,
            ]);

            AuditLog::create([
                'user_id' => $by->id,
                'action' => $cut ? 'PAYMENT_CANCEL_AFTER_CLOSE' : 'PAYMENT_CANCEL',
                'study_id' => $payment->studies->first()?->id,
                'model_type' => Payment::class,
                'model_id' => $payment->id,
                'description' => sprintf(
                    'Cobro #%d (nota %s) de $%s cancelado%s por %s, autorizó %s (#%d). Motivo: %s',
                    $payment->id,
                    $payment->receipt_folio ?? '—',
                    number_format((float) $payment->total, 2),
                    $cut ? ' con el corte CERRADO' : '',
                    $by->name,
                    $authorizer->name,
                    $authorizer->id,
                    $reason,
                ),
                'old_values' => ['cancelled_at' => null],
                'new_values' => [
                    'cancelled_at' => $payment->cancelled_at->toDateTimeString(),
                    'cancel_authorized_by' => $authorizer->id,
                    'total' => (float) $payment->total,
                    'studies' => $payment->studies->pluck('id')->all(),
                ],
                'ip_address' => $ip,
                'user_agent' => $userAgent,
            ]);
        });

        return $payment;
    }

    /** Clave del freno de PIN de supervisor por usuario. */
    public static function pinKey(User $user): string
    {
        return 'cancel-pin:'.$user->id;
    }

    /**
     * Supervisor que autoriza. Quien pide debe poder tocar el cobro; si no es supervisor, el PIN
     * identifica al supervisor y aquí se verifica su rol.
     */
    private function authorizer(Payment $payment, User $by, bool $cutClosed, ?string $pin, ?string $ip, ?string $userAgent): User
    {
        if ($cutClosed) {
            if ($by->role !== UserRole::ADMIN) {
                throw new AuthorizationException(sprintf(
                    'El corte del %s de %s ya está cerrado: solo un Administrador puede cancelar este cobro.',
                    $payment->created_at->format('d/m/Y'),
                    $payment->collectedBy->name ?? 'el cajero',
                ));
            }

            return $by;
        }

        if (Gate::forUser($by)->allows('supervisar-caja')) {
            return $by;
        }
        if ($by->id !== (int) $payment->collected_by) {
            throw new AuthorizationException('Solo el cajero que cobró o un supervisor de caja puede cancelar este cobro.');
        }

        $key = self::pinKey($by);
        if (RateLimiter::tooManyAttempts($key, self::PIN_MAX_ATTEMPTS)) {
            $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);
            throw ValidationException::withMessages(['supervisor_pin' => "Demasiados PIN incorrectos. Espera {$minutes} min o pide al supervisor que cancele."]);
        }

        $pin = trim((string) $pin);
        if ($pin === '') {
            throw ValidationException::withMessages(['supervisor_pin' => 'Cancelar un cobro requiere la autorización de un supervisor: captura su PIN.']);
        }

        $supervisor = User::where('pin', $pin)->where('active', true)->first();
        if (! $supervisor || ! Gate::forUser($supervisor)->allows('supervisar-caja')) {
            RateLimiter::hit($key, self::PIN_DECAY_SECONDS);
            AuditLog::create([
                'user_id' => $by->id,
                'action' => 'PAYMENT_CANCEL_PIN_REJECTED',
                'model_type' => Payment::class,
                'model_id' => $payment->id,
                'description' => "PIN de supervisor rechazado al cancelar el cobro #{$payment->id} (no corresponde a un supervisor de caja activo).",
                'ip_address' => $ip,
                'user_agent' => $userAgent,
            ]);
            throw ValidationException::withMessages(['supervisor_pin' => 'El PIN no corresponde a un supervisor de caja activo.']);
        }
        RateLimiter::clear($key);

        return $supervisor;
    }

    /**
     * Reversa el canje y la acumulación de puntos del cobro: primero el canje (devuelve saldo),
     * luego lo ganado. Si el paciente ya gastó lo ganado, la cancelación no procede.
     */
    private function reverseLoyalty(Payment $payment, string $reason): void
    {
        $movements = LoyaltyPointMovement::where('payment_id', $payment->id)
            ->whereIn('type', [LoyaltyPointMovement::TYPE_REDEEM, LoyaltyPointMovement::TYPE_EARN])
            ->whereNotExists(fn ($q) => $q->from('loyalty_point_movements as rev')
                ->whereColumn('rev.reverses_id', 'loyalty_point_movements.id'))
            ->orderByRaw('CASE WHEN type = ? THEN 0 ELSE 1 END', [LoyaltyPointMovement::TYPE_REDEEM])
            ->orderBy('id')
            ->get();

        foreach ($movements as $movement) {
            try {
                $this->loyalty->reverse($movement, "Cancelación del cobro #{$payment->id}: {$reason}");
            } catch (RuntimeException $e) {
                throw ValidationException::withMessages(['error' => 'No se puede cancelar: '.$e->getMessage()
                    .' Pide a un administrador un ajuste de puntos antes de cancelar.']);
            }
        }
    }
}

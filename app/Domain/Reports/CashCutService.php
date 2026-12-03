<?php

namespace App\Domain\Reports;

use App\Models\AuditLog;
use App\Models\CashCut;
use App\Models\Payment;
use App\Models\PaymentChangeLog;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * CIERRE DEL CORTE DE CAJA: uno por cajero y fecha de cobro.
 *
 *  - Manual: el cajero cierra el suyo; un supervisor puede cerrar el de cualquiera (lo decide el
 *    controlador con el gate `supervisar-caja`).
 *  - Automático a las 23:59 (comando `caja:cerrar-cortes`, programado en routes/console.php y
 *    disparable por /tasks/close-cash-cuts): cierra el corte de cada cajero que cobró ese día.
 *  - IDEMPOTENTE: cerrar un corte ya cerrado devuelve el cierre existente sin tocarlo (además del
 *    índice único user_id + cut_date en la base).
 *
 * Un corte cerrado no se edita: el cajero ya no puede modificar sus cobros ni cobrar más ese día;
 * los cambios posteriores los hace solo un Administrador y van a la bitácora (PaymentChangeService).
 *
 * REABRIR (solo `supervisar-caja`, con motivo): el cierre vigente queda como historial
 * (is_current NULL) y el corte vuelve a estar abierto: el cajero cobra de nuevo y el cierre
 * automático de las 23:59 lo vuelve a cerrar con un cierre nuevo.
 */
final class CashCutService
{
    public function __construct(private readonly CorteService $corte) {}

    /** Cierre VIGENTE del corte (null = abierto). */
    public function find(int $userId, string $date): ?CashCut
    {
        return CashCut::current()->where('user_id', $userId)->whereDate('cut_date', $date)->first();
    }

    public function isClosed(int $userId, string $date): bool
    {
        return CashCut::current()->where('user_id', $userId)->whereDate('cut_date', $date)->exists();
    }

    /** Corte (cerrado) al que pertenece un cobro: el de su cajero en su fecha de cobro. */
    public function cutForPayment(Payment $payment): ?CashCut
    {
        return $this->find((int) $payment->collected_by, $payment->created_at->toDateString());
    }

    /**
     * Cierra el corte de un cajero en una fecha y fotografía sus totales.
     *
     * @param  User|null  $by  quién cierra (null = cierre automático del sistema)
     */
    public function close(int $userId, string $date, ?User $by, string $type = CashCut::TYPE_MANUAL): CashCut
    {
        if ($existing = $this->find($userId, $date)) {
            return $existing;
        }

        $report = $this->corte->build($date, $date, $userId);
        $cashier = User::find($userId);

        try {
            $cut = CashCut::create([
                'user_id' => $userId,
                'branch_id' => $cashier?->branch_id,
                'cut_date' => $date,
                'closed_at' => Carbon::now(),
                'closed_by' => $by?->id,
                'close_type' => $type,
                'totals' => CorteService::snapshot($report),
                'is_current' => true,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Otro proceso lo cerró al mismo tiempo (p. ej. el automático): gana el primero.
            return $this->find($userId, $date);
        }

        AuditLog::create([
            'user_id' => $by?->id,
            'action' => 'CASH_CUT_CLOSE',
            'model_type' => CashCut::class,
            'model_id' => $cut->id,
            'description' => sprintf(
                'Corte de %s del %s cerrado (%s%s). Pagados $%s · cobrado $%s · no cobrado $%s.',
                $cashier?->name ?? "usuario #{$userId}",
                $date,
                $type === CashCut::TYPE_AUTO ? 'automático' : 'manual',
                $by ? " por {$by->name}" : '',
                number_format($report['totals']['pagados'], 2),
                number_format($report['totals']['cobrado'], 2),
                number_format($report['totals']['no_cobrado'], 2),
            ),
            'new_values' => $cut->totals,
        ]);

        return $cut;
    }

    /**
     * Reabre un corte cerrado (solo supervisor de caja; lo autoriza el controlador). El cierre
     * queda como historial con quién, cuándo y por qué, y la reapertura va a payment_change_logs
     * (renglón del corte, sin cobro) y a audit_log.
     */
    public function reopen(int $userId, string $date, User $by, string $reason, ?string $ip = null): CashCut
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new \InvalidArgumentException('Reabrir un corte requiere un motivo.');
        }

        return DB::transaction(function () use ($userId, $date, $by, $reason, $ip) {
            $cut = CashCut::current()->where('user_id', $userId)->whereDate('cut_date', $date)->lockForUpdate()->first();
            if (! $cut) {
                throw new \InvalidArgumentException('Ese corte no está cerrado.');
            }

            $cut->update([
                'is_current' => null, // NULL, nunca false: el único admite varios cierres reabiertos
                'reopened_at' => Carbon::now(),
                'reopened_by' => $by->id,
                'reopen_reason' => $reason,
            ]);

            PaymentChangeLog::create([
                'payment_id' => null,
                'user_id' => $by->id,
                'cash_cut_id' => $cut->id,
                'field' => 'corte',
                'old_value' => 'cerrado ('.$cut->close_type.', '.$cut->closed_at?->format('Y-m-d H:i').')',
                'new_value' => 'reabierto',
                'reason' => $reason,
                'after_close' => true,
                'ip_address' => $ip,
            ]);

            $cashier = User::find($userId);
            AuditLog::create([
                'user_id' => $by->id,
                'action' => 'CASH_CUT_REOPEN',
                'model_type' => CashCut::class,
                'model_id' => $cut->id,
                'description' => sprintf('Corte de %s del %s reabierto por %s. Motivo: %s',
                    $cashier?->name ?? "usuario #{$userId}", $date, $by->name, $reason),
                'old_values' => ['closed_at' => $cut->closed_at?->toDateTimeString(), 'close_type' => $cut->close_type, 'totals' => $cut->totals],
                'ip_address' => $ip,
            ]);

            return $cut;
        });
    }

    /**
     * Cierre automático: cierra el corte de cada cajero que cobró en la fecha.
     *
     * @return array{closed:int, already:int}
     */
    public function closeAllForDate(string $date): array
    {
        $closed = 0;
        $already = 0;

        $userIds = Payment::query()
            ->whereBetween('created_at', [$date.' 00:00:00', $date.' 23:59:59'])
            ->distinct()
            ->pluck('collected_by');

        foreach ($userIds as $userId) {
            if ($this->isClosed((int) $userId, $date)) {
                $already++;

                continue;
            }
            $this->close((int) $userId, $date, null, CashCut::TYPE_AUTO);
            $closed++;
        }

        return ['closed' => $closed, 'already' => $already];
    }
}

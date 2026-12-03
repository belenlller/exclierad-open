<?php

namespace App\Domain\Billing;

use App\Enums\PaymentMethod;
use App\Models\Payment;

/**
 * Renglones NETOS de las formas de pago de un cobro: la fuente única que usan el corte, la forma
 * SAT y el recibo.
 *
 * Convención del POS: cada renglón guarda lo RECIBIDO (bruto) y el cambio vive en
 * `payments.change_given`. El cambio sale del efectivo: el dinero que se devuelve no es venta.
 * Un cobro sin renglones (anterior a las formas múltiples) es un solo renglón con su forma
 * dominante por el total.
 *
 * NO se ajusta nada para que cuadre: si los renglones netos no suman el total, el corte lo
 * marca como "no cuadra" y lo manda a Revisar, en vez de esconder la diferencia.
 */
final class TenderBreakdown
{
    /**
     * @return list<array{tender_id:int|null,method:string,amount:float}>
     */
    public static function lines(Payment $payment): array
    {
        $tenders = $payment->relationLoaded('tenders') ? $payment->tenders : $payment->tenders()->get();

        $lines = $tenders->isNotEmpty()
            ? $tenders->map(fn ($t) => [
                'tender_id' => (int) $t->id,
                'method' => (string) $t->method,
                'amount' => round((float) $t->amount, 2),
            ])->values()->all()
            : [[
                'tender_id' => null,
                'method' => (string) $payment->payment_method,
                'amount' => round((float) $payment->total, 2),
            ]];

        // Solo hay cambio que descontar si los renglones guardan lo recibido (bruto).
        $change = $tenders->isNotEmpty() ? round((float) ($payment->change_given ?? 0), 2) : 0.0;
        foreach ($lines as $i => $line) {
            if ($change <= 0) {
                break;
            }
            if ($line['method'] !== PaymentMethod::EFECTIVO->value) {
                continue;
            }
            $take = min($line['amount'], $change);
            $lines[$i]['amount'] = round($line['amount'] - $take, 2);
            $change = round($change - $take, 2);
        }

        return $lines;
    }

    /** Diferencia entre los renglones netos y el total del cobro (0 = cuadra). */
    public static function difference(Payment $payment, ?array $lines = null): float
    {
        $lines ??= self::lines($payment);

        return round(array_sum(array_column($lines, 'amount')) - (float) $payment->total, 2);
    }
}

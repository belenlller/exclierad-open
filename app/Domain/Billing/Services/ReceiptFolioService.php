<?php

namespace App\Domain\Billing\Services;

use App\Models\Payment;
use Illuminate\Support\Facades\DB;

/**
 * Asignación transaccional del folio de nota de venta.
 *
 * El número de "Nota de Venta" es un consecutivo GLOBAL (no por sucursal). El consecutivo vive en
 * `folio_sequences` ('receipt_note') y se entrega bajo `lockForUpdate`, de modo
 * que dos cobros simultáneos nunca reciban el mismo folio.
 *
 * Pagos nuevos: folio al momento de crear el pago (PaymentController::store).
 * Pagos sin folio (anteriores a esta numeración): folio bajo demanda al pedir su primer recibo.
 */
class ReceiptFolioService
{
    /** Nombre de la secuencia del folio de nota de venta. */
    public const SEQUENCE = 'receipt_note';

    /**
     * Entrega el siguiente folio consecutivo de la secuencia.
     *
     * Usa DB::transaction: si ya hay una transacción abierta (ej. el cobro POS)
     * se anida como savepoint, así un rollback del cobro también regresa el
     * folio y no quedan huecos en la serie.
     */
    public function next(): int
    {
        return DB::transaction(function () {
            $sequence = DB::table('folio_sequences')
                ->where('name', self::SEQUENCE)
                ->lockForUpdate()
                ->first();

            if ($sequence === null) {
                // Resguardo: si la secuencia no existe (BD nueva sin la fila sembrada),
                // se crea continuando la numeración de los pagos (MAX(payments.id) + 1).
                $value = (int) DB::table('payments')->max('id') + 1;

                DB::table('folio_sequences')->insert([
                    'name' => self::SEQUENCE,
                    'next_value' => $value + 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return $value;
            }

            DB::table('folio_sequences')
                ->where('name', self::SEQUENCE)
                ->update([
                    'next_value' => $sequence->next_value + 1,
                    'updated_at' => now(),
                ]);

            return (int) $sequence->next_value;
        });
    }

    /**
     * Garantiza que el pago tenga folio de nota de venta y lo regresa.
     *
     * Para pagos sin folio (folio NULL) lo asigna en este momento.
     * Se relee la fila con lockForUpdate para que dos pestañas pidiendo el
     * recibo del mismo pago a la vez no asignen dos folios distintos.
     */
    public function ensureFolio(Payment $payment): int
    {
        if ($payment->receipt_folio !== null) {
            return (int) $payment->receipt_folio;
        }

        $folio = DB::transaction(function () use ($payment) {
            /** @var Payment $locked */
            $locked = Payment::whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->receipt_folio === null) {
                $locked->receipt_folio = $this->next();
                $locked->save();
            }

            return (int) $locked->receipt_folio;
        });

        $payment->receipt_folio = $folio;

        return $folio;
    }
}

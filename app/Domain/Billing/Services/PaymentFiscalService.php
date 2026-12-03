<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\TenderBreakdown;
use App\Enums\PaymentMethod;
use App\Models\Payment;

/**
 * Reglas FISCALES del cobro, reutilizables por el corte y por la facturación.
 *
 * Reglas probadas en operación (caja y facturación):
 *  - La intención de factura se captura en caja: 'PG' (público en general), 'CD' (con datos
 *    fiscales) o ninguna. Se guarda como DATO (`payments.invoice_intent`).
 *  - Efectivo sin solicitud de factura no se factura.
 *  - Un mixto sin marca se trata como PG (y por eso su efectivo va "por facturar").
 *  - En un mixto, la forma SAT es la del monto mayor SIN contar puntos.
 *  - Cortesía y puntos no son ingreso facturable: la cortesía no se factura y el canje de puntos
 *    en el CFDI es descuento.
 *
 * Decisión (pendiente de confirmar con el negocio): un cobro de UNA sola forma bancaria sin marca
 * se trata como PG, porque el depósito es visible en el banco; el convenio se factura al convenio
 * (CD). Si cambia, se cambia solo `effectiveIntent()`.
 */
final class PaymentFiscalService
{
    public const INTENT_PG = 'PG';
    public const INTENT_CD = 'CD';

    /** @var string[] */
    public const INTENTS = [self::INTENT_PG, self::INTENT_CD];

    // Cubos de facturación del corte.
    public const BUCKET_FACTURADO = 'facturado';
    public const BUCKET_POR_FACTURAR = 'por_facturar';
    public const BUCKET_REVISAR = 'revisar';
    public const BUCKET_NO_SE_FACTURA = 'no_se_factura';

    /** Lo que la caja escribe en el folio cuando la factura aún no existe. */
    public const PENDING_FOLIO_MARKERS = ['PENDIENTE', 'PEND', 'SIN FAC', 'SIN FACT', 'SIN FACTURA', 'S/F', 'SF', 'POR FACTURAR'];

    /** Formas que no son ingreso facturable. */
    private const NOT_INVOICEABLE = ['cortesia', 'puntos'];

    public static function intentLabel(?string $intent): string
    {
        return match ($intent) {
            self::INTENT_PG => 'Público en general',
            self::INTENT_CD => 'Con datos fiscales',
            default => 'Sin factura',
        };
    }

    /**
     * Intención efectiva: la capturada, o la que dictan las reglas cuando no hay marca.
     *
     * @param  list<array{method:string,amount:float}>|null  $lines  renglones netos (TenderBreakdown)
     */
    public function effectiveIntent(Payment $payment, ?array $lines = null): ?string
    {
        if (in_array($payment->invoice_intent, self::INTENTS, true)) {
            return $payment->invoice_intent;
        }

        $lines ??= TenderBreakdown::lines($payment);
        $billable = array_values(array_filter($lines, fn ($l) => $l['amount'] > 0 && ! in_array($l['method'], self::NOT_INVOICEABLE, true)));
        if ($billable === []) {
            return null;
        }

        $methods = array_unique(array_column($billable, 'method'));
        if (in_array(PaymentMethod::CREDITO->value, $methods, true)) {
            return self::INTENT_CD; // el convenio se factura al convenio
        }

        $withoutPoints = array_filter($lines, fn ($l) => $l['amount'] > 0 && $l['method'] !== PaymentMethod::PUNTOS->value);
        if (count($withoutPoints) > 1) {
            return self::INTENT_PG; // mixto sin marca = PG
        }

        if ($methods === [PaymentMethod::EFECTIVO->value]) {
            return null; // efectivo sin solicitud no se factura
        }

        return self::INTENT_PG;
    }

    /**
     * Forma de pago SAT (c_FormaPago) del cobro: la del renglón de mayor monto sin contar puntos.
     */
    public function satFormaPago(Payment $payment, ?array $lines = null): string
    {
        $method = $this->dominantMethod($payment, $lines);

        return $method ? (PaymentMethod::tryFrom($method)?->satFormaPago() ?? '99') : '99';
    }

    /** Clave de la forma de mayor monto sin contar puntos (null si solo hubo puntos). */
    public function dominantMethod(Payment $payment, ?array $lines = null): ?string
    {
        $lines ??= TenderBreakdown::lines($payment);
        $candidates = array_values(array_filter($lines, fn ($l) => $l['method'] !== PaymentMethod::PUNTOS->value));
        if ($candidates === []) {
            return null;
        }
        // Mayor monto; en empate, el primero capturado.
        usort($candidates, fn ($a, $b) => $b['amount'] <=> $a['amount']);

        return $candidates[0]['method'];
    }

    /** Monto que se factura: el total sin cortesía ni puntos. */
    public function invoiceableAmount(Payment $payment, ?array $lines = null): float
    {
        $lines ??= TenderBreakdown::lines($payment);
        $excluded = array_sum(array_map(
            fn ($l) => in_array($l['method'], self::NOT_INVOICEABLE, true) ? $l['amount'] : 0.0,
            $lines,
        ));

        return round(max(0.0, (float) $payment->total - $excluded), 2);
    }

    /**
     * Clase del texto capturado como folio de factura:
     *  - 'vacio': nada capturado.
     *  - 'pendiente': "PENDIENTE", "SIN FAC"… (la factura aún no existe).
     *  - 'folio': parece folio (serie opcional + número, o UUID de CFDI).
     *  - 'texto': cualquier otra cosa (va a Revisar).
     */
    public function folioClass(?string $folio): string
    {
        $f = strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $folio)));
        if ($f === '') {
            return 'vacio';
        }
        if (in_array(rtrim($f, '.'), self::PENDING_FOLIO_MARKERS, true)) {
            return 'pendiente';
        }
        if (preg_match('/^[A-Z]{0,6}[- ]?\d{1,12}$/', $f)
            || preg_match('/^[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}$/', $f)) {
            return 'folio';
        }

        return 'texto';
    }

    /**
     * Cubo de facturación del cobro: facturado / por facturar / revisar / no se factura.
     *
     * @param  bool  $stamped  ¿tiene un CFDI timbrado ligado?
     */
    public function bucket(Payment $payment, bool $stamped, ?array $lines = null): string
    {
        $lines ??= TenderBreakdown::lines($payment);

        if ($this->invoiceableAmount($payment, $lines) <= 0) {
            return self::BUCKET_NO_SE_FACTURA;
        }
        if ($stamped) {
            return self::BUCKET_FACTURADO;
        }

        return match ($this->folioClass($payment->billing_folio)) {
            'folio' => self::BUCKET_FACTURADO,
            'texto' => self::BUCKET_REVISAR,
            default => $this->effectiveIntent($payment, $lines) !== null
                ? self::BUCKET_POR_FACTURAR
                : self::BUCKET_NO_SE_FACTURA,
        };
    }
}

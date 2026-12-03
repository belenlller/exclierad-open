<?php

namespace App\Domain\Billing\Exceptions;

use RuntimeException;

/**
 * Error del dominio de facturación (Facturapi / CFDI). Lleva un status HTTP sugerido y, opcionalmente,
 * el cuerpo de error que devolvió Facturapi para mostrarlo/registrarlo.
 */
class BillingException extends RuntimeException
{
    public function __construct(
        string $message,
        public int $status = 502,
        public ?array $facturapiError = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}

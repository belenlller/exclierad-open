<?php

namespace App\Domain\Billing\Exceptions;

use RuntimeException;

/**
 * Descuento mayor al 10 % sin aprobación válida de un Administrador.
 *
 * `$pinRejected` distingue un PIN que no corresponde a un Administrador (cuenta como intento
 * fallido para el freno anti fuerza bruta y queda en audit_log) de un PIN que simplemente no se
 * capturó.
 */
class DiscountApprovalException extends RuntimeException
{
    public function __construct(string $message, public bool $pinRejected = false)
    {
        parent::__construct($message);
    }
}

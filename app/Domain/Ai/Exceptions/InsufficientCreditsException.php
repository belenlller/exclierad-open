<?php

namespace App\Domain\Ai\Exceptions;

use Exception;
use Throwable;

/**
 * Se lanza cuando el monedero de la clínica no tiene saldo suficiente para una llamada de IA.
 * Código 402 (Payment Required) para que el front lo distinga.
 */
class InsufficientCreditsException extends Exception
{
    public function __construct(
        string $message = 'Saldo de créditos IA insuficiente. Recarga el monedero para continuar.',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 402, $previous);
    }
}

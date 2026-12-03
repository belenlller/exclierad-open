<?php

namespace App\Domain\Ai\Exceptions;

use Exception;
use Throwable;

/** Falla del proveedor de IA (HTTP no exitoso, respuesta vacía/ilegible, timeout). */
class AiProviderException extends Exception
{
    public function __construct(string $message = 'Error del proveedor de IA.', int $code = 502, ?Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}

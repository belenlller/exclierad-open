<?php

namespace App\Domain\Ai\Exceptions;

use Exception;
use Throwable;

/**
 * El dictado local (whisper.cpp en el mismo servidor) no respondió o respondió mal. Es una clase aparte
 * de AiProviderException a propósito: con DICTATION_PROVIDER=local nadie debe caer a la nube en silencio.
 */
class LocalDictationUnavailableException extends Exception
{
    public function __construct(string $message = 'El dictado local no está disponible.', int $code = 503, ?Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}

<?php

namespace App\Domain\Ai\Exceptions;

use Exception;
use Throwable;

/**
 * La grabación no trae un dictado: silencio, un tono, ruido, una prueba de micrófono o un texto que no es
 * una interpretación. No se estructura nada y no se llena ningún campo (riesgo clínico: un informe que
 * nadie dictó). El controlador responde 422 con MESSAGE.
 */
class NoDictationException extends Exception
{
    public const MESSAGE = 'No se detectó un dictado en la grabación, así que no se llenó ningún campo. '
        .'Intenta de nuevo, más cerca del micrófono.';

    public function __construct(public readonly string $stage = 'transcripcion', ?Throwable $previous = null)
    {
        parent::__construct(self::MESSAGE, 422, $previous);
    }
}

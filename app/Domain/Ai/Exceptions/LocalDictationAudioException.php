<?php

namespace App\Domain\Ai\Exceptions;

use Exception;
use Throwable;

/**
 * El audio del dictado local no se pudo usar (ffmpeg no lo leyó, viene vacío o dura más de lo permitido).
 * Es culpa de la grabación, no del servicio: el controlador responde 422 y el navegador sigue dictando.
 */
class LocalDictationAudioException extends Exception
{
    public function __construct(string $message = 'No se pudo leer el audio de la grabación.', int $code = 422, ?Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}

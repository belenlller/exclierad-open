<?php

namespace App\Domain\Illustration\Exceptions;

/**
 * El modelo respondió pero sin imagen (filtro de seguridad del proveedor o negativa). No es una
 * falla técnica: se archiva con su motivo y no se sustituye por nada.
 */
class IllustrationRefusedException extends \RuntimeException
{
    /** @param array{input_tokens: int, output_tokens: int} $usage tokens reales de esa respuesta */
    public function __construct(string $message, public readonly array $usage = ['input_tokens' => 0, 'output_tokens' => 0])
    {
        parent::__construct($message);
    }
}

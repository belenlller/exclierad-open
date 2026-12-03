<?php

namespace App\Domain\Hl7;

/**
 * Error al procesar un mensaje. `ackCode` es lo que se responde (AE = error de aplicación, AR =
 * rechazo) y `errorCode` el código de la tabla HL7 0357 que va en ERR-3.
 */
class Hl7Exception extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $ackCode = 'AE',
        public readonly string $errorCode = '207',
        public readonly ?string $location = null,
    ) {
        parent::__construct($message);
    }
}

<?php

namespace App\Domain\Hl7;

/** Quien manda un mensaje y regresa el ACK (MllpClient en producción; un doble en pruebas). */
interface MllpSender
{
    /** @throws MllpTransportException sin conexión o sin ACK a tiempo */
    public function send(string $message): string;
}

<?php

namespace App\Domain\Hl7;

/** Falla de red al enviar (sin conexión, sin ACK a tiempo): el mensaje se reintenta. */
class MllpTransportException extends \RuntimeException {}

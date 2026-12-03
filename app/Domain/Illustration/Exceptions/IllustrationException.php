<?php

namespace App\Domain\Illustration\Exceptions;

/**
 * Falla del módulo con un mensaje pensado para la pantalla del médico. Cualquier otra excepción se
 * muestra con un texto genérico: su mensaje puede traer rutas de disco o detalles internos.
 */
class IllustrationException extends \RuntimeException {}

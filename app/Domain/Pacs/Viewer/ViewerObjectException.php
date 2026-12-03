<?php

declare(strict_types=1);

namespace App\Domain\Pacs\Viewer;

use RuntimeException;

/** Error al crear, validar, guardar o leer un objeto del visor; el código es el estado HTTP que se responde. */
final class ViewerObjectException extends RuntimeException {}

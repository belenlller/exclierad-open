<?php

namespace App\Support;

use RuntimeException;

/** Lo pedido tocaría la reserva de disco del servidor (DiskSpace). Es pasajero: se puede reintentar después. */
final class InsufficientDiskSpace extends RuntimeException {}

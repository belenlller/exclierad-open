<?php

namespace App\Support\Zip;

use RuntimeException;

/** Un ZIP rebasó lo permitido (bytes realmente descomprimidos, entradas o espacio libre). */
final class ZipLimitExceeded extends RuntimeException {}

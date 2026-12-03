<?php

namespace App\Domain\Ldap;

use App\Models\User;

/**
 * Resultado de un intento de acceso por directorio. La persona siempre ve el mismo mensaje genérico;
 * el motivo solo queda en la bitácora (audit_log).
 */
final class DirectoryLoginResult
{
    public const OK = 'ok';

    public const INVALID = 'invalid';        // no existe en el directorio o contraseña incorrecta

    public const DISABLED = 'disabled';      // deshabilitada en el directorio o bloqueada aquí

    public const NO_GROUP = 'no_group';      // existe pero ningún grupo suyo está mapeado

    public const CONFLICT = 'conflict';      // su usuario ya es de una cuenta local u otra persona

    public const UNAVAILABLE = 'unavailable'; // el directorio no respondió o está mal configurado

    public function __construct(
        public readonly string $status,
        public readonly ?User $user = null,
        public readonly string $detail = '',
    ) {}

    public function ok(): bool
    {
        return $this->status === self::OK && $this->user !== null;
    }
}

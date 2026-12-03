<?php

namespace App\Domain\Ldap;

/**
 * Persona tal como la ve el directorio LDAP o AD. Nunca lleva la contraseña.
 */
final class DirectoryEntry
{
    /**
     * @param  list<string>  $groups  DN de los grupos a los que pertenece
     */
    public function __construct(
        public readonly string $dn,
        public readonly ?string $guid,
        public readonly string $username,
        public readonly string $name,
        public readonly ?string $email,
        public readonly array $groups = [],
        // Cuenta deshabilitada según el propio directorio (bit 2 de userAccountControl en AD).
        public readonly bool $disabled = false,
    ) {}
}

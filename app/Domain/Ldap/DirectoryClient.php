<?php

namespace App\Domain\Ldap;

/**
 * Lo que el sistema necesita de un directorio LDAP o Active Directory. La implementación real es
 * NativeLdapClient (extensión ldap de PHP); las pruebas usan un doble.
 */
interface DirectoryClient
{
    /**
     * Busca a la persona con el filtro de usuario (LDAP_USER_FILTER) usando la cuenta de servicio.
     * null si no existe, si el filtro la excluye (deshabilitada) o si hay más de una coincidencia.
     *
     * @throws DirectoryUnavailable
     */
    public function findUser(string $username): ?DirectoryEntry;

    /**
     * Comprueba la contraseña con un bind como la propia persona. No guarda nada.
     *
     * @throws DirectoryUnavailable si el directorio no responde (distinto de «contraseña incorrecta»)
     */
    public function verifyPassword(string $dn, string $password): bool;

    /**
     * Todas las personas que cumplen el filtro de usuario (para `ldap:sync --import`).
     *
     * @return iterable<DirectoryEntry>
     *
     * @throws DirectoryUnavailable
     */
    public function allUsers(): iterable;

    /**
     * Abre la conexión con TLS y hace bind con la cuenta de servicio. Para la prueba de conexión.
     *
     * @throws DirectoryUnavailable
     */
    public function ping(): void;
}

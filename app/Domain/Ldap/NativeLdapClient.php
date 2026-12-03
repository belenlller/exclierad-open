<?php

namespace App\Domain\Ldap;

use LDAP\Connection;

/**
 * Cliente de directorio con la extensión ldap de PHP, sin librerías de terceros (docs/LDAP.md explica
 * por qué). Reglas que no se aflojan:
 *  - Siempre cifrado: LDAPS o StartTLS, con el certificado del servidor verificado (TLS_REQCERT demand)
 *    y TLS 1.2 como mínimo. No existe un modo en claro.
 *  - Todo valor que viene de la persona entra a un filtro escapado (RFC 4515, ldap_escape).
 *  - La búsqueda usa la cuenta de servicio; la contraseña de la persona solo se usa en un bind aparte y
 *    nunca se guarda ni se escribe en bitácora.
 */
class NativeLdapClient implements DirectoryClient
{
    // Errores de libldap que significan «no hubo con quién hablar» (no «contraseña incorrecta»).
    private const SERVER_DOWN = -1;

    private const CONNECT_ERROR = -11;

    private const TIMEOUT = -5;

    private const INVALID_CREDENTIALS = 49;

    /** @param  array<string, mixed>  $config  config('ldap') */
    public function __construct(private readonly array $config) {}

    public static function fromConfig(): self
    {
        return new self((array) config('ldap'));
    }

    public function findUser(string $username): ?DirectoryEntry
    {
        $username = trim($username);
        if ($username === '' || strlen($username) > 256 || str_contains($username, "\0")) {
            return null;
        }

        $conn = $this->serviceConnection();
        try {
            $filter = $this->userFilter(ldap_escape($username, '', LDAP_ESCAPE_FILTER));
            // Tope de 2: con dos coincidencias la persona es ambigua y no entra.
            $result = @ldap_search($conn, $this->baseDn(), $filter, $this->userAttributes(), 0, 2, $this->timeout());
            if ($result === false) {
                $this->failIfDown($conn, 'búsqueda de usuario');

                return null;
            }
            if (ldap_count_entries($conn, $result) !== 1) {
                return null;
            }

            return $this->toEntry($conn, ldap_first_entry($conn, $result), $username);
        } finally {
            @ldap_unbind($conn);
        }
    }

    public function verifyPassword(string $dn, string $password): bool
    {
        // Un bind con contraseña vacía es un bind anónimo y el servidor lo acepta: nunca se intenta.
        if ($dn === '' || $password === '' || str_contains($password, "\0")) {
            return false;
        }

        $conn = $this->connect();
        try {
            if (@ldap_bind($conn, $dn, $password)) {
                return true;
            }
            $errno = ldap_errno($conn);
            if ($errno === self::INVALID_CREDENTIALS) {
                return false;
            }
            $this->failIfDown($conn, 'validación de la contraseña');

            // Otros rechazos del servidor (cuenta bloqueada, contraseña vencida): no entra.
            return false;
        } finally {
            @ldap_unbind($conn);
        }
    }

    public function allUsers(): iterable
    {
        $conn = $this->serviceConnection();
        try {
            // Comodín interno (no viene de la persona): todas las cuentas que pasa el filtro.
            $filter = $this->userFilter('*');
            $cookie = '';
            do {
                $controls = [['oid' => LDAP_CONTROL_PAGEDRESULTS, 'value' => ['size' => 500, 'cookie' => $cookie]]];
                $result = @ldap_search($conn, $this->baseDn(), $filter, $this->userAttributes(), 0, 0, $this->timeout(), LDAP_DEREF_NEVER, $controls);
                if ($result === false) {
                    $this->failIfDown($conn, 'lista de usuarios');
                    throw new DirectoryUnavailable('El directorio rechazó la lista de usuarios: '.ldap_error($conn));
                }
                $respControls = [];
                $errcode = 0;
                @ldap_parse_result($conn, $result, $errcode, $matched, $message, $referrals, $respControls);

                for ($e = ldap_first_entry($conn, $result); $e !== false; $e = ldap_next_entry($conn, $e)) {
                    $entry = $this->toEntry($conn, $e, null);
                    if ($entry !== null) {
                        yield $entry;
                    }
                }
                $cookie = $respControls[LDAP_CONTROL_PAGEDRESULTS]['value']['cookie'] ?? '';
            } while (is_string($cookie) && $cookie !== '');
        } finally {
            @ldap_unbind($conn);
        }
    }

    public function ping(): void
    {
        @ldap_unbind($this->serviceConnection());
    }

    // ---------------------------------------------------------------- conexión

    private function connect(): Connection
    {
        if (! extension_loaded('ldap')) {
            throw new DirectoryUnavailable('La extensión ldap de PHP no está instalada.');
        }
        $encryption = (string) ($this->config['encryption'] ?? '');
        if (! in_array($encryption, ['ldaps', 'starttls'], true)) {
            throw new DirectoryUnavailable('LDAP_ENCRYPTION debe ser «ldaps» o «starttls»; no hay modo sin cifrar.');
        }
        $host = trim((string) ($this->config['host'] ?? ''));
        $port = (int) ($this->config['port'] ?? 0);
        if ($host === '' || preg_match('/[\s\/]/', $host) || $port < 1 || $port > 65535) {
            throw new DirectoryUnavailable('LDAP_HOST o LDAP_PORT no son válidos.');
        }

        // Opciones TLS a nivel proceso, antes de abrir la conexión: la extensión de esta versión de PHP
        // no expone LDAP_OPT_X_TLS_NEWCTX para fijarlas por conexión. Siempre verifican el certificado.
        ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_DEMAND);
        ldap_set_option(null, LDAP_OPT_X_TLS_PROTOCOL_MIN, LDAP_OPT_X_TLS_PROTOCOL_TLS1_2);
        $ca = trim((string) ($this->config['ca_cert'] ?? ''));
        if ($ca !== '') {
            if (! is_readable($ca)) {
                throw new DirectoryUnavailable('No se puede leer LDAP_CA_CERT.');
            }
            ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, $ca);
        }

        $scheme = $encryption === 'ldaps' ? 'ldaps' : 'ldap';
        $conn = @ldap_connect("{$scheme}://{$host}:{$port}");
        if (! $conn instanceof Connection) {
            throw new DirectoryUnavailable('No se pudo preparar la conexión al directorio.');
        }
        ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($conn, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($conn, LDAP_OPT_NETWORK_TIMEOUT, $this->timeout());
        ldap_set_option($conn, LDAP_OPT_TIMELIMIT, $this->timeout());

        if ($encryption === 'starttls' && ! @ldap_start_tls($conn)) {
            $error = ldap_error($conn);
            @ldap_unbind($conn);
            throw new DirectoryUnavailable('StartTLS falló: '.$error);
        }

        return $conn;
    }

    private function serviceConnection(): Connection
    {
        $bindDn = (string) ($this->config['bind_dn'] ?? '');
        $bindPassword = (string) ($this->config['bind_password'] ?? '');
        if ($bindDn === '' || $bindPassword === '') {
            throw new DirectoryUnavailable('Falta la cuenta de servicio (LDAP_BIND_DN y LDAP_BIND_PASSWORD).');
        }
        if ($this->baseDn() === '') {
            throw new DirectoryUnavailable('Falta LDAP_BASE_DN.');
        }

        $conn = $this->connect();
        if (! @ldap_bind($conn, $bindDn, $bindPassword)) {
            $error = ldap_error($conn);
            @ldap_unbind($conn);
            throw new DirectoryUnavailable('La cuenta de servicio no pudo entrar al directorio: '.$error);
        }

        return $conn;
    }

    /** Lanza DirectoryUnavailable si el error es de red o de TLS (no una respuesta del servidor). */
    private function failIfDown(Connection $conn, string $what): void
    {
        $errno = ldap_errno($conn);
        if (in_array($errno, [self::SERVER_DOWN, self::CONNECT_ERROR, self::TIMEOUT], true)) {
            throw new DirectoryUnavailable("El directorio no respondió ({$what}): ".ldap_error($conn));
        }
    }

    // ---------------------------------------------------------------- lectura

    private function toEntry(Connection $conn, mixed $entry, ?string $typed): ?DirectoryEntry
    {
        if ($entry === false || $entry === null) {
            return null;
        }
        $dn = (string) ldap_get_dn($conn, $entry);
        $username = $this->first($conn, $entry, $this->attr('username_attribute')) ?? $typed;
        if ($dn === '' || $username === null || $username === '') {
            return null;
        }
        $name = $this->first($conn, $entry, $this->attr('name_attribute'))
            ?? $this->first($conn, $entry, 'cn')
            ?? $username;
        $email = $this->first($conn, $entry, $this->attr('email_attribute'));
        $email = $email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;

        $uac = $this->first($conn, $entry, 'userAccountControl');
        $disabled = $uac !== null && ctype_digit($uac) && (((int) $uac) & 2) === 2;

        return new DirectoryEntry(
            dn: $dn,
            guid: $this->guid($conn, $entry),
            username: $username,
            name: $name,
            email: $email,
            groups: $this->groups($conn, $entry, $dn, $username),
            disabled: $disabled,
        );
    }

    /** @return list<string> DN de los grupos: atributo memberOf y, si hay filtro, búsqueda de grupos. */
    private function groups(Connection $conn, mixed $entry, string $dn, string $username): array
    {
        $groups = [];
        $attr = $this->attr('group_attribute');
        if ($attr !== '') {
            $values = @ldap_get_values_len($conn, $entry, $attr);
            if (is_array($values)) {
                unset($values['count']);
                array_push($groups, ...array_map('strval', $values));
            }
        }

        $groupFilter = trim((string) ($this->config['group_filter'] ?? ''));
        if ($groupFilter !== '') {
            $filter = strtr($groupFilter, [
                '{dn}' => ldap_escape($dn, '', LDAP_ESCAPE_FILTER),
                '{username}' => ldap_escape($username, '', LDAP_ESCAPE_FILTER),
            ]);
            $result = @ldap_search($conn, $this->baseDn(), $filter, ['1.1'], 0, 0, $this->timeout());
            if ($result === false) {
                $this->failIfDown($conn, 'búsqueda de grupos');
            } else {
                for ($g = ldap_first_entry($conn, $result); $g !== false; $g = ldap_next_entry($conn, $g)) {
                    $groups[] = (string) ldap_get_dn($conn, $g);
                }
            }
        }

        return array_values(array_unique($groups));
    }

    /** objectGUID (binario en AD) como «hex:…»; entryUUID (texto) tal cual. Máximo 64 caracteres. */
    private function guid(Connection $conn, mixed $entry): ?string
    {
        $attr = $this->attr('guid_attribute');
        if ($attr === '') {
            return null;
        }
        $values = @ldap_get_values_len($conn, $entry, $attr);
        if (! is_array($values) || ($values['count'] ?? 0) < 1) {
            return null;
        }
        $raw = (string) $values[0];
        $guid = preg_match('/^[\x21-\x7e]+$/', $raw) ? $raw : 'hex:'.bin2hex($raw);

        return strlen($guid) <= 64 ? $guid : null;
    }

    private function first(Connection $conn, mixed $entry, string $attr): ?string
    {
        if ($attr === '') {
            return null;
        }
        $values = @ldap_get_values_len($conn, $entry, $attr);
        if (! is_array($values) || ($values['count'] ?? 0) < 1) {
            return null;
        }
        $value = trim((string) $values[0]);

        return $value === '' ? null : $value;
    }

    /** @return list<string> */
    private function userAttributes(): array
    {
        return array_values(array_unique(array_filter([
            $this->attr('username_attribute'),
            $this->attr('name_attribute'),
            $this->attr('email_attribute'),
            $this->attr('guid_attribute'),
            $this->attr('group_attribute'),
            'cn',
            'userAccountControl',
        ])));
    }

    private function userFilter(string $escapedUsername): string
    {
        $filter = trim((string) ($this->config['user_filter'] ?? ''));
        if ($filter === '' || ! str_contains($filter, '{username}')) {
            throw new DirectoryUnavailable('LDAP_USER_FILTER debe incluir {username}.');
        }

        return str_replace('{username}', $escapedUsername, $filter);
    }

    private function attr(string $key): string
    {
        return trim((string) ($this->config[$key] ?? ''));
    }

    private function baseDn(): string
    {
        return trim((string) ($this->config['base_dn'] ?? ''));
    }

    private function timeout(): int
    {
        return max(1, min(30, (int) ($this->config['timeout'] ?? 5)));
    }
}

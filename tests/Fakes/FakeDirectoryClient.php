<?php

namespace Tests\Fakes;

use App\Domain\Ldap\DirectoryClient;
use App\Domain\Ldap\DirectoryEntry;
use App\Domain\Ldap\DirectoryUnavailable;

/**
 * Directorio en memoria para las pruebas. Datos ficticios. Registra cada llamada para comprobar que
 * una cuenta local nunca consulta el directorio.
 */
class FakeDirectoryClient implements DirectoryClient
{
    /** @var array<string, array{entry: DirectoryEntry, password: string}> */
    public array $people = [];

    public bool $down = false;

    /** @var list<string> */
    public array $calls = [];

    public function add(string $username, string $password, array $groups, array $extra = []): DirectoryEntry
    {
        $entry = new DirectoryEntry(
            dn: "uid={$username},ou=usuarios,dc=ejemplo,dc=test",
            guid: $extra['guid'] ?? 'guid-'.$username,
            username: $username,
            name: $extra['name'] ?? 'Persona '.$username,
            email: array_key_exists('email', $extra) ? $extra['email'] : "{$username}@ejemplo.test",
            groups: $groups,
            disabled: $extra['disabled'] ?? false,
        );
        $this->people[$username] = ['entry' => $entry, 'password' => $password];

        return $entry;
    }

    public function remove(string $username): void
    {
        unset($this->people[$username]);
    }

    public function findUser(string $username): ?DirectoryEntry
    {
        $this->calls[] = "find:{$username}";
        $this->failIfDown();

        return $this->people[$username]['entry'] ?? null;
    }

    public function verifyPassword(string $dn, string $password): bool
    {
        $this->calls[] = "bind:{$dn}";
        $this->failIfDown();
        if ($password === '') {
            return false;
        }
        foreach ($this->people as $p) {
            if ($p['entry']->dn === $dn) {
                return hash_equals($p['password'], $password);
            }
        }

        return false;
    }

    public function allUsers(): iterable
    {
        $this->calls[] = 'all';
        $this->failIfDown();

        return array_map(fn ($p) => $p['entry'], array_values($this->people));
    }

    public function ping(): void
    {
        $this->calls[] = 'ping';
        $this->failIfDown();
    }

    private function failIfDown(): void
    {
        if ($this->down) {
            throw new DirectoryUnavailable('El directorio no respondió (prueba).');
        }
    }
}

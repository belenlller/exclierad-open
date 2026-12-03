<?php

namespace App\Domain\Ldap;

use App\Models\AuditLog;
use App\Models\LdapGroupMapping;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Acceso y sincronización de cuentas con el directorio LDAP o AD (docs/LDAP.md).
 *
 * El directorio es la fuente de verdad de las cuentas `auth_source = 'ldap'`: contraseña, nombre,
 * correo, rol y unidad (por el mapeo de grupos) y si siguen activas. Las cuentas locales no se tocan
 * nunca: si el usuario del directorio ya es de una cuenta local, es un conflicto y no se ligan solas.
 */
class DirectoryUserSync
{
    private DirectoryClient $client;

    public function __construct(?DirectoryClient $client = null)
    {
        $this->client = $client ?? NativeLdapClient::fromConfig();
    }

    public static function enabled(): bool
    {
        return (bool) config('ldap.enabled');
    }

    /**
     * La cuenta del directorio cuyo usuario es EXACTAMENTE lo tecleado. La base compara sin acentos ni mayúsculas
     * (utf8mb4_unicode_ci: «betó.tecnico» = «beto.tecnico»), así que la comparación final se hace en PHP, byte a
     * byte (revisión de seguridad 2.0, I1).
     */
    public static function exactDirectoryAccount(string $identifier): ?User
    {
        if ($identifier === '') {
            return null;
        }

        return User::where('auth_source', 'ldap')->where('username', $identifier)->get()
            ->first(fn (User $u) => $u->username === $identifier);
    }

    /**
     * Llave del límite de intentos por cuenta del directorio: sin mayúsculas, acentos ni anchos (NFKC + ASCII),
     * para que todas las formas de escribir un mismo usuario compartan el contador (I2).
     */
    public static function attemptsKey(string $identifier): string
    {
        $value = trim($identifier);
        if (class_exists(\Normalizer::class)) {
            $value = (string) \Normalizer::normalize($value, \Normalizer::FORM_KC);
        }

        return 'ldap-cuenta:'.sha1(Str::lower(Str::ascii($value)));
    }

    public function client(): DirectoryClient
    {
        return $this->client;
    }

    /**
     * Intento de acceso: busca, valida la contraseña con un bind y da de alta o actualiza la cuenta
     * local. Nada de la contraseña se guarda.
     *
     * @param  array{ip?: ?string, ua?: ?string}  $context
     */
    public function attempt(string $identifier, string $password, array $context = []): DirectoryLoginResult
    {
        $identifier = trim($identifier);
        $known = self::exactDirectoryAccount($identifier);

        try {
            $entry = $this->client->findUser($identifier);
            if ($entry === null || $entry->disabled) {
                // Aquí solo se da de baja si el directorio contesta que ESA persona (mismo GUID) está deshabilitada.
                // Que no encuentre lo tecleado no basta: con otra forma de escribir el usuario («betó.tecnico»)
                // cualquiera, sin la contraseña, sacaría a la persona de su sesión (revisión de seguridad 2.0, I1).
                // Las bajas por ausencia las hace `ldap:sync`, que tiene tope de proporción.
                if ($known && $entry?->disabled && $entry->guid !== null && $entry->guid === $known->directory_guid) {
                    $this->disable($known, 'está deshabilitada en el directorio', $context);

                    return new DirectoryLoginResult(DirectoryLoginResult::DISABLED, $known, 'deshabilitada en el directorio');
                }

                return new DirectoryLoginResult(DirectoryLoginResult::INVALID, null, $entry ? 'deshabilitada en el directorio' : 'no existe en el directorio');
            }

            if (! $this->client->verifyPassword($entry->dn, $password)) {
                return new DirectoryLoginResult(DirectoryLoginResult::INVALID, $known, 'contraseña rechazada por el directorio');
            }
        } catch (DirectoryUnavailable $e) {
            return new DirectoryLoginResult(DirectoryLoginResult::UNAVAILABLE, $known, $e->getMessage());
        }

        $mapping = GroupRoleResolver::resolve($entry->groups);
        if ($mapping === null) {
            $owner = $this->findLocal($entry);
            if ($owner instanceof User && $owner->isDirectoryAccount()) {
                $this->disable($owner, 'ya no pertenece a ningún grupo mapeado', $context);
            }

            return new DirectoryLoginResult(DirectoryLoginResult::NO_GROUP, null, 'sin grupo mapeado');
        }

        [$user, $conflict] = $this->upsert($entry, $mapping, $context);
        if ($user === null) {
            return new DirectoryLoginResult(DirectoryLoginResult::CONFLICT, null, $conflict);
        }
        if (! $user->active) {
            // Bloqueada a mano por el Administrador: el directorio no la reabre.
            return new DirectoryLoginResult(DirectoryLoginResult::DISABLED, $user, 'cuenta desactivada en el sistema');
        }

        return new DirectoryLoginResult(DirectoryLoginResult::OK, $user);
    }

    /**
     * Sincronización (comando `ldap:sync`): primero lee todo del directorio y arma el plan; si el
     * directorio falla a medio camino no se cambia nada. Si el plan desactivaría más de la fracción
     * permitida de las cuentas activas, se detiene (salvo $force).
     *
     * @return array{updated: int, disabled: int, created: int, conflicts: int, unchanged: int, dry_run: bool, plan: list<string>}
     */
    public function sync(bool $import = false, bool $dryRun = false, bool $force = false): array
    {
        $mappings = LdapGroupMapping::query()->get();
        $users = User::where('auth_source', 'ldap')->orderBy('id')->get();

        $toUpdate = [];
        $toDisable = [];
        $plan = [];
        foreach ($users as $user) {
            $entry = $this->client->findUser((string) $user->username);
            if ($entry !== null && $user->directory_guid && $entry->guid && $entry->guid !== $user->directory_guid) {
                $entry = null; // mismo usuario, otra persona: la cuenta vieja se da de baja
            }
            if ($entry === null || $entry->disabled) {
                if ($user->active) {
                    $toDisable[] = [$user, 'no aparece en el directorio o está deshabilitada'];
                    $plan[] = "desactivar {$user->username}: no aparece en el directorio o está deshabilitada";
                }

                continue;
            }
            $mapping = GroupRoleResolver::resolve($entry->groups, $mappings);
            if ($mapping === null) {
                if ($user->active) {
                    $toDisable[] = [$user, 'ya no pertenece a ningún grupo mapeado'];
                    $plan[] = "desactivar {$user->username}: sin grupo mapeado";
                }

                continue;
            }
            $toUpdate[] = [$entry, $mapping];
        }

        $toCreate = [];
        if ($import) {
            foreach ($this->client->allUsers() as $entry) {
                if ($entry->disabled || $this->findLocal($entry) !== null) {
                    continue;
                }
                $mapping = GroupRoleResolver::resolve($entry->groups, $mappings);
                if ($mapping !== null) {
                    $toCreate[] = [$entry, $mapping];
                    $plan[] = "alta {$entry->username}: {$mapping->role->label()}";
                }
            }
        }

        $active = $users->where('active', true)->count();
        $ratio = (float) config('ldap.sync_max_disable_ratio', 0.5);
        if (! $force && $active >= 4 && count($toDisable) > $ratio * $active) {
            throw new RuntimeException(sprintf(
                'La sincronización desactivaría %d de %d cuentas activas del directorio (tope %d %%). Revisa LDAP_USER_FILTER y LDAP_BASE_DN; con --force se aplica de todos modos.',
                count($toDisable), $active, (int) round($ratio * 100),
            ));
        }

        $stats = ['updated' => 0, 'disabled' => 0, 'created' => 0, 'conflicts' => 0, 'unchanged' => 0, 'dry_run' => $dryRun, 'plan' => $plan];
        if ($dryRun) {
            $stats['disabled'] = count($toDisable);
            $stats['created'] = count($toCreate);

            return $stats;
        }

        foreach ($toDisable as [$user, $reason]) {
            $this->disable($user, $reason);
            $stats['disabled']++;
        }
        foreach ([...$toUpdate, ...$toCreate] as [$entry, $mapping]) {
            [$user, $conflict, $changed] = $this->upsert($entry, $mapping) + [2 => false];
            if ($user === null) {
                $stats['conflicts']++;
                $stats['plan'][] = "conflicto {$entry->username}: {$conflict}";
            } elseif ($changed === 'created') {
                $stats['created']++;
            } elseif ($changed) {
                $stats['updated']++;
            } else {
                $stats['unchanged']++;
            }
        }

        return $stats;
    }

    /**
     * Alta o actualización de la cuenta local desde el directorio.
     *
     * @return array{0: ?User, 1: string, 2: bool|string} [cuenta, motivo del conflicto, cambió ('created'|true|false)]
     */
    private function upsert(DirectoryEntry $entry, LdapGroupMapping $mapping, array $context = []): array
    {
        if (mb_strlen($entry->username) > 60) {
            return [null, 'el usuario del directorio pasa de 60 caracteres', false];
        }

        $user = $this->findLocal($entry);
        if ($user !== null && ! $user->isDirectoryAccount()) {
            return [null, 'el usuario ya pertenece a una cuenta local', false];
        }
        if ($user !== null && $user->directory_guid && $entry->guid && $user->directory_guid !== $entry->guid) {
            return [null, 'el usuario ya pertenece a otra persona del directorio', false];
        }

        // El correo es único: si ya lo usa otra cuenta, esta se queda sin correo (o con el que tenía).
        $email = $entry->email;
        if ($email !== null && User::where('email', $email)->when($user, fn ($q) => $q->where('id', '!=', $user->id))->exists()) {
            $email = $user?->email;
        }

        $attributes = [
            'name' => Str::limit($entry->name, 255, ''),
            'username' => $entry->username,
            'email' => $email,
            'role' => $mapping->role,
            'branch_id' => $mapping->branch_id,
            // Los roles mapeables no llevan convenio ni ficha de médico que envía.
            'payer_id' => null,
            'doctor_id' => null,
        ];

        return DB::transaction(function () use ($user, $entry, $attributes, $context) {
            if ($user === null) {
                $user = new User;
                $user->forceFill($attributes + [
                    // Contraseña local aleatoria: la cuenta solo entra por el directorio.
                    'password' => Hash::make(Str::random(64)),
                    'pin' => $this->newPin(),
                    'active' => true,
                    'show_kpis' => false,
                    'auth_source' => 'ldap',
                    'directory_guid' => $entry->guid,
                    'directory_synced_at' => now(),
                ])->save();

                $this->audit('USER_DIRECTORY_PROVISIONED', $user, "Cuenta creada desde el directorio LDAP: {$user->username} ({$user->role->label()}).", null, $this->snapshot($user), $context);

                return [$user, '', 'created'];
            }

            $before = $this->snapshot($user);
            $user->forceFill($attributes);
            if ($user->directory_guid === null && $entry->guid !== null) {
                $user->directory_guid = $entry->guid;
            }
            // Reactivación solo si la baja vino del directorio; una baja manual se respeta.
            if (! $user->active && $user->directory_disabled_at !== null) {
                $user->active = true;
                $user->directory_disabled_at = null;
            }
            $changed = $user->isDirty(array_keys($before));
            $user->directory_synced_at = now();
            $user->save();

            if ($changed) {
                $this->audit('USER_DIRECTORY_UPDATED', $user, "Cuenta actualizada desde el directorio LDAP: {$user->username}.", $before, $this->snapshot($user), $context);
            }

            return [$user, '', $changed];
        });
    }

    /** Baja por el directorio: inactiva, anota cuándo e invalida las cookies «recordarme». */
    private function disable(User $user, string $reason, array $context = []): void
    {
        if (! $user->active) {
            return;
        }
        $user->forceFill([
            'active' => false,
            'directory_disabled_at' => now(),
            'directory_synced_at' => now(),
            'remember_token' => Str::random(60),
        ])->save();

        $this->audit('USER_DIRECTORY_DISABLED', $user, "Cuenta desactivada por el directorio LDAP ({$reason}): {$user->username}.", ['active' => true], ['active' => false], $context);
    }

    private function findLocal(DirectoryEntry $entry): ?User
    {
        if ($entry->guid !== null) {
            $byGuid = User::where('directory_guid', $entry->guid)->first();
            if ($byGuid) {
                return $byGuid;
            }
        }

        return User::where('username', $entry->username)->first();
    }

    /** @return array<string, mixed> */
    private function snapshot(User $user): array
    {
        return [
            'name' => $user->name,
            'username' => $user->username,
            'email' => $user->email,
            'role' => $user->role?->value,
            'branch_id' => $user->branch_id,
            'active' => (bool) $user->active,
        ];
    }

    private function newPin(): string
    {
        do {
            $pin = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        } while (User::where('pin', $pin)->exists());

        return $pin;
    }

    private function audit(string $action, User $user, string $description, ?array $old, ?array $new, array $context): void
    {
        AuditLog::create([
            'user_id' => $user->id,
            'action' => $action,
            'description' => $description,
            'model_type' => User::class,
            'model_id' => $user->id,
            'old_values' => $old,
            'new_values' => $new,
            'ip_address' => $context['ip'] ?? null,
            'user_agent' => $context['ua'] ?? null,
        ]);
    }
}

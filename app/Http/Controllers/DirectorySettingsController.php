<?php

namespace App\Http\Controllers;

use App\Domain\Ldap\DirectoryUnavailable;
use App\Domain\Ldap\DirectoryUserSync;
use App\Domain\Ldap\GroupRoleResolver;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\LdapGroupMapping;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Configuración › Directorio LDAP (numerales 4 y 74; docs/LDAP.md). Solo el Administrador (`can:es-admin`
 * en las rutas). La conexión se configura en .env; aquí se ve su estado (sin la contraseña), se mapean
 * grupos a roles y unidades que ya existen, se prueba la conexión y se sincroniza.
 */
class DirectorySettingsController extends Controller
{
    public function index(Request $request): Response
    {
        $cfg = (array) config('ldap');

        return Inertia::render('DirectorioLdap', [
            'status' => [
                'enabled' => (bool) ($cfg['enabled'] ?? false),
                'extension' => extension_loaded('ldap'),
                'host' => $cfg['host'] ?? '',
                'port' => $cfg['port'] ?? null,
                'encryption' => $cfg['encryption'] ?? '',
                'ca_cert' => ($cfg['ca_cert'] ?? '') !== '',
                'base_dn' => $cfg['base_dn'] ?? '',
                'bind_dn' => $cfg['bind_dn'] ?? '',
                // Solo si existe; la contraseña nunca sale del servidor.
                'bind_password_set' => ($cfg['bind_password'] ?? '') !== '',
                'user_filter' => $cfg['user_filter'] ?? '',
                'group_attribute' => $cfg['group_attribute'] ?? '',
                'group_filter' => $cfg['group_filter'] ?? '',
                'guid_attribute' => $cfg['guid_attribute'] ?? '',
            ],
            'mappings' => LdapGroupMapping::with('branch:id,name')->orderBy('priority')->orderBy('id')->get()
                ->map(fn (LdapGroupMapping $m) => [
                    'id' => $m->id,
                    'group' => $m->group,
                    // Por nombre solo ya no se aplica (revisión de seguridad 2.0, I3): la pantalla lo señala.
                    'applies' => \App\Domain\Ldap\GroupRoleResolver::isDn((string) $m->group),
                    'role' => $m->role->value,
                    'role_label' => $m->role->label(),
                    'branch_id' => $m->branch_id,
                    'branch' => $m->branch?->name,
                    'priority' => $m->priority,
                ]),
            'roles' => collect(LdapGroupMapping::mappableRoles())
                ->map(fn (UserRole $r) => ['value' => $r->value, 'label' => $r->label()])->values(),
            'branches' => Branch::orderBy('name')->get(['id', 'name']),
            'directoryUsers' => User::where('auth_source', 'ldap')->orderBy('name')
                ->get(['id', 'name', 'username', 'role', 'branch_id', 'active', 'directory_synced_at', 'directory_disabled_at'])
                ->map(fn (User $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'username' => $u->username,
                    'role_label' => $u->role?->label(),
                    'active' => (bool) $u->active,
                    'synced_at' => $u->directory_synced_at?->format('Y-m-d H:i'),
                    'disabled_by_directory' => $u->directory_disabled_at !== null,
                ]),
            'testResult' => $request->session()->get('ldap_test'),
        ]);
    }

    public function storeMapping(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'id' => ['nullable', 'integer', 'exists:ldap_group_mappings,id'],
            // DN completo (revisión de seguridad 2.0, I3): un nombre solo coincidía con grupos de cualquier OU.
            'group' => ['required', 'string', 'max:500', Rule::unique('ldap_group_mappings', 'group')->ignore($request->input('id')),
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (! \App\Domain\Ldap\GroupRoleResolver::isDn((string) $value)) {
                        $fail('Escribe el DN completo del grupo (por ejemplo cn=rad-tecnicos,ou=grupos,dc=hospital,dc=gob): un nombre solo coincide con grupos del mismo nombre en cualquier OU.');
                    }
                }],
            'role' => ['required', 'integer', Rule::in(array_map(fn (UserRole $r) => $r->value, LdapGroupMapping::mappableRoles()))],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'priority' => ['required', 'integer', 'min:0', 'max:999'],
        ], [
            'group.unique' => 'Ese grupo ya tiene un mapeo.',
            'role.in' => 'Ese rol no se asigna desde el directorio (Médico referente y Dependencia se dan de alta a mano).',
        ]);
        $data['group'] = trim($data['group']);

        $mapping = LdapGroupMapping::find($data['id'] ?? null);
        $old = $mapping?->only(['group', 'role', 'branch_id', 'priority']);
        $mapping ??= new LdapGroupMapping;
        $mapping->fill(collect($data)->except('id')->all())->save();

        $this->audit($request, 'USER_DIRECTORY_MAPPING_SAVED', "Mapeo de grupo del directorio guardado: {$mapping->group} → {$mapping->role->label()}.",
            $old ? array_map(fn ($v) => $v instanceof UserRole ? $v->value : $v, $old) : null,
            ['group' => $mapping->group, 'role' => $mapping->role->value, 'branch_id' => $mapping->branch_id, 'priority' => $mapping->priority]);

        return back()->with('success', 'Mapeo guardado. Se aplica en el siguiente acceso o sincronización de cada persona.');
    }

    public function destroyMapping(Request $request, int $id): RedirectResponse
    {
        $mapping = LdapGroupMapping::findOrFail($id);
        $old = ['group' => $mapping->group, 'role' => $mapping->role->value, 'branch_id' => $mapping->branch_id, 'priority' => $mapping->priority];
        $mapping->delete();

        $this->audit($request, 'USER_DIRECTORY_MAPPING_DELETED', "Mapeo de grupo del directorio eliminado: {$old['group']}.", $old, null);

        return back()->with('success', 'Mapeo eliminado. Quien solo tenía ese grupo queda sin acceso en su siguiente acceso o sincronización.');
    }

    /** Prueba de conexión; con un usuario, muestra cómo lo ve el directorio y qué rol le tocaría. Sin contraseña. */
    public function test(Request $request): RedirectResponse
    {
        $data = $request->validate(['username' => ['nullable', 'string', 'max:256']]);
        $sync = app(DirectoryUserSync::class);
        $result = ['ok' => false, 'message' => '', 'user' => null];

        try {
            $sync->client()->ping();
            $result['ok'] = true;
            $result['message'] = 'Conexión cifrada y cuenta de servicio aceptadas.';
            if (! empty($data['username'])) {
                $entry = $sync->client()->findUser($data['username']);
                if ($entry === null) {
                    $result['message'] .= ' El usuario no aparece con el filtro configurado (no existe, está deshabilitado o es ambiguo).';
                } else {
                    $mapping = GroupRoleResolver::resolve($entry->groups);
                    $result['user'] = [
                        'dn' => $entry->dn,
                        'username' => $entry->username,
                        'name' => $entry->name,
                        'email' => $entry->email,
                        'groups' => $entry->groups,
                        'disabled' => $entry->disabled,
                        'role' => $mapping?->role->label(),
                        'branch' => $mapping?->branch?->name,
                    ];
                }
            }
        } catch (DirectoryUnavailable $e) {
            $result['message'] = $e->getMessage();
        }

        $this->audit($request, 'USER_DIRECTORY_TEST', 'Prueba de conexión al directorio LDAP: '.($result['ok'] ? 'correcta' : 'falló').'.', null, null);

        return back()->with('ldap_test', $result);
    }

    public function sync(Request $request): RedirectResponse
    {
        if (! DirectoryUserSync::enabled()) {
            return back()->with('error', 'El directorio está apagado (LDAP_ENABLED=false).');
        }
        try {
            $s = app(DirectoryUserSync::class)->sync();
        } catch (DirectoryUnavailable|RuntimeException $e) {
            return back()->with('error', 'Sin cambios: '.$e->getMessage());
        }

        $summary = "Actualizadas {$s['updated']}, desactivadas {$s['disabled']}, sin cambio {$s['unchanged']}, conflictos {$s['conflicts']}.";
        $this->audit($request, 'USER_DIRECTORY_SYNC', 'Sincronización con el directorio LDAP desde Configuración: '.$summary, null, null);

        return back()->with('success', 'Sincronización terminada. '.$summary);
    }

    private function audit(Request $request, string $action, string $description, ?array $old, ?array $new): void
    {
        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'description' => $description,
            'model_type' => LdapGroupMapping::class,
            'old_values' => $old,
            'new_values' => $new,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}

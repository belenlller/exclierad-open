<?php

namespace App\Http\Controllers\Matriz2;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\UserViewOverride;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Matriz 2, renglón 67: copiar los permisos de un usuario a otro, o a un grupo de usuarios a la vez. Los grupos
 * por puesto ya existían (plantillas por rol, RoleViewSetting); esto copia los ajustes propios de una persona
 * (UserViewOverride) y, si se pide, su rol. Solo el Administrador; cada copia queda en bitácora con lo que había.
 * Las vistas sensibles siguen sin poder escalar más allá del rol (lo decide ViewAccess al resolver).
 */
class PermissionCopyController extends Controller
{
    public function copy(Request $request): RedirectResponse
    {
        abort_unless(Gate::allows('es-admin'), 403);
        $data = $request->validate([
            'source_user_id' => ['required', 'integer', 'exists:users,id'],
            'target_user_ids' => ['required', 'array', 'min:1', 'max:100'],
            'target_user_ids.*' => ['integer', 'distinct', 'exists:users,id', 'different:source_user_id'],
            'copy_role' => ['boolean'],
        ], ['target_user_ids.*.different' => 'No se copian permisos de un usuario a sí mismo.']);

        $source = User::findOrFail($data['source_user_id']);
        $overrides = UserViewOverride::where('user_id', $source->id)->get(['view_key', 'capability', 'enabled']);
        $targets = User::whereIn('id', $data['target_user_ids'])->get();
        $copyRole = (bool) ($data['copy_role'] ?? false);
        // Nadie queda como Administrador por una copia: ese rol se asigna a mano.
        abort_if($copyRole && $source->role === UserRole::ADMIN, 422, 'El rol Administrador no se copia; asígnalo a mano en la cuenta.');

        DB::transaction(function () use ($request, $source, $overrides, $targets, $copyRole) {
            foreach ($targets as $target) {
                $before = UserViewOverride::where('user_id', $target->id)->get(['view_key', 'capability', 'enabled'])
                    ->map(fn ($o) => "{$o->view_key}|{$o->capability}=".($o->enabled ? 'on' : 'off'))->all();
                UserViewOverride::where('user_id', $target->id)->delete();
                foreach ($overrides as $o) {
                    UserViewOverride::create(['user_id' => $target->id, 'view_key' => $o->view_key, 'capability' => $o->capability, 'enabled' => $o->enabled]);
                }
                $oldRole = $target->role;
                if ($copyRole && $target->role !== $source->role) {
                    $target->forceFill(['role' => $source->role])->save();
                }
                AuditLog::create([
                    'user_id' => $request->user()->id,
                    'action' => 'USER_PERMISSIONS_COPIED',
                    'model_type' => User::class,
                    'model_id' => $target->id,
                    'description' => "Permisos de {$source->name} copiados a {$target->name}".($copyRole ? ' (con el rol '.$source->role?->label().')' : '').'.',
                    'old_values' => ['role' => $oldRole?->value, 'overrides' => $before],
                    'new_values' => ['role' => $target->role?->value, 'overrides' => $overrides->count(), 'source_user_id' => $source->id],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            }
        });

        return back()->with('success', 'Permisos copiados a '.$targets->count().' '.($targets->count() === 1 ? 'usuario' : 'usuarios').'.');
    }
}

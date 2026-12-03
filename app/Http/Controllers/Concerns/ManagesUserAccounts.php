<?php

namespace App\Http\Controllers\Concerns;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Reglas comunes del alta/edición de cuentas del personal (Configuración → Usuarios y Catálogos).
 * Se entra con USUARIO o con correo: al menos uno de los dos, ambos únicos; el correo es opcional
 * porque muchas personas no tienen uno real. Cuando un administrador pone una contraseña nueva a
 * otra persona (contraseña temporal, p. ej. sin correo para restablecerla), queda en audit_log.
 */
trait ManagesUserAccounts
{
    /** @return array<string, mixed> */
    protected function accountRules(Request $request): array
    {
        return [
            // Sin @ ni espacios (el login decide por la @ si busca usuario o correo) y solo ASCII (matriz 2,
            // renglón 7): letras sin acento, números, punto, guion y guion bajo.
            'username' => ['nullable', 'required_without:email', 'string', 'max:60', ...\App\Domain\Access\AccessPolicy::usernameRules(),
                Rule::unique('users', 'username')->ignore($request->id)],
            'email' => ['nullable', 'required_without:username', 'email', 'max:255',
                Rule::unique('users', 'email')->ignore($request->id)],
        ];
    }

    /** @return array<string, string> */
    protected function accountMessages(): array
    {
        return [
            'username.required_without' => 'Captura el usuario o el correo: con uno de los dos se entra.',
            'email.required_without' => 'Captura el usuario o el correo: con uno de los dos se entra.',
            ...\App\Domain\Access\AccessPolicy::messages(),
        ];
    }

    /** @return list<mixed> contraseña del alta o edición: obligatoria al crear, ASCII (matriz 2, renglón 7) */
    protected function accountPasswordRules(Request $request): array
    {
        return [$request->id ? 'nullable' : 'required', 'string', 'min:6', ...\App\Domain\Access\AccessPolicy::passwordRules()];
    }

    /** Bitácora de la contraseña puesta por un administrador a una cuenta existente (sin la contraseña). */
    protected function auditPasswordSetByAdmin(Request $request, User $user): void
    {
        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'USER_PASSWORD_SET_BY_ADMIN',
            'model_type' => User::class,
            'model_id' => $user->id,
            'description' => "Contraseña temporal asignada por un administrador a la cuenta #{$user->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }

    /**
     * Cada cambio de rol o de correo queda en la bitácora: quién, a qué cuenta, de qué a qué (29-nov-2026, H3).
     * `$antes` es ['role' => …, 'email' => …] de la cuenta antes de guardar, o null si la cuenta es nueva.
     */
    protected function auditRoleOrEmailChange(Request $request, User $user, ?array $antes): void
    {
        $rolAhora = $user->role?->value;
        if ($antes === null || ($antes['role'] ?? null) !== $rolAhora) {
            AuditLog::create([
                'user_id' => $request->user()->id, 'action' => 'USER_ROLE_CHANGED',
                'model_type' => User::class, 'model_id' => $user->id,
                'old_values' => ['role' => $antes['role'] ?? null], 'new_values' => ['role' => $rolAhora],
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);
        }
        if ($antes !== null && mb_strtolower((string) ($antes['email'] ?? '')) !== mb_strtolower((string) $user->email)) {
            AuditLog::create([
                'user_id' => $request->user()->id, 'action' => 'USER_EMAIL_CHANGED',
                'model_type' => User::class, 'model_id' => $user->id,
                'old_values' => ['email' => $antes['email'] ?? null], 'new_values' => ['email' => $user->email],
                'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);
        }
    }
}

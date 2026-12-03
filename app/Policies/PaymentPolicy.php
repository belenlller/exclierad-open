<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Payment;
use App\Models\User;

/**
 * Autorización a nivel de objeto para pagos (M-001).
 *
 * El PIN de cobro NO autoriza nada — solo identifica al cobrador (AGENTS §6).
 * Crear cobros: perfiles del gate 'cobrar'. Ver recibos: finanzas ve todo;
 * los perfiles de caja solo los de su sucursal. Cancelar: quien cobró o un supervisor de caja.
 */
class PaymentPolicy
{
    public function view(User $user, Payment $payment): bool
    {
        if ($user->can('ver-finanzas')) {
            return true;
        }

        if ($user->role === UserRole::RECEPCION) {
            return $payment->branch_id === null
                || ($user->branch_id !== null && (int) $user->branch_id === (int) $payment->branch_id);
        }

        return false;
    }

    public function create(User $user): bool
    {
        return $user->can('cobrar');
    }

    /**
     * Pedir la cancelación de un cobro: el cajero que lo cobró o un supervisor de caja (nunca el
     * capturista, que solo agrega). Quién AUTORIZA (supervisor por PIN, Administrador si el corte
     * ya cerró) lo decide PaymentCancellationService.
     */
    public function cancel(User $user, Payment $payment): bool
    {
        if (! $user->can('cobrar') || ! $user->can('editar')) {
            return false;
        }

        return $user->can('supervisar-caja') || (int) $payment->collected_by === (int) $user->id;
    }
}

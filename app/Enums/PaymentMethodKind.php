<?php

namespace App\Enums;

/**
 * Clase de una forma de pago para el corte de caja:
 *  - CAJA: dinero físico que entra al cajón (efectivo).
 *  - BANCO: dinero que llega al banco (tarjeta, cheque, transferencia).
 *  - NO_COBRADO: la venta cuenta, pero no entra dinero (convenio, cortesía, puntos).
 *
 * La clasificación vive en el código (PaymentMethod::kind) y NO es editable desde el catálogo:
 * de ella depende que el corte cuadre. El catálogo solo renombra u oculta.
 */
enum PaymentMethodKind: string
{
    case CAJA = 'caja';
    case BANCO = 'banco';
    case NO_COBRADO = 'no_cobrado';

    public function label(): string
    {
        return match ($this) {
            self::CAJA => 'Caja',
            self::BANCO => 'Banco',
            self::NO_COBRADO => 'No cobrado',
        };
    }
}

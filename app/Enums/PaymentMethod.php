<?php

namespace App\Enums;

/**
 * Formas de pago: las 8 claves FIJAS del dominio y su clasificación para el corte.
 *
 * Fuente única de las CLAVES y de las REGLAS (clase caja/banco/no cobrado, campos que captura,
 * clave SAT). El NOMBRE visible y si aparece en el selector viven en el catálogo
 * (`payment_method_settings`, App\Domain\Billing\PaymentMethodCatalog), que solo permite
 * renombrar u ocultar: una clave nunca se borra porque hay cobros que la usan.
 *
 * Las claves 'debito'/'credito' se conservan por compatibilidad con los pagos ya registrados
 * (son tarjeta de débito / tarjeta de crédito).
 */
enum PaymentMethod: string
{
    case EFECTIVO = 'efectivo';
    case TARJETA_DEBITO = 'debito';
    case TARJETA_CREDITO = 'credito';
    case CHEQUE = 'cheque';
    case TRANSFERENCIA = 'transferencia';
    case CREDITO = 'credito_convenio'; // crédito institucional / convenio: se factura al convenio
    case CORTESIA = 'cortesia';
    // Canje de la tarjeta de cliente frecuente: no es dinero; en el CFDI es descuento.
    case PUNTOS = 'puntos';

    /** Nombre por defecto (el catálogo puede renombrarlo). */
    public function label(): string
    {
        return match ($this) {
            self::EFECTIVO => 'Efectivo',
            self::TARJETA_DEBITO => 'Tarjeta de débito',
            self::TARJETA_CREDITO => 'Tarjeta de crédito',
            self::CHEQUE => 'Cheque',
            self::TRANSFERENCIA => 'Transferencia',
            self::CREDITO => 'Crédito institucional / convenio',
            self::CORTESIA => 'Cortesía',
            self::PUNTOS => 'Puntos (canje)',
        };
    }

    /** Clase para el corte: caja, banco o no cobrado. No es editable desde el catálogo. */
    public function kind(): PaymentMethodKind
    {
        return match ($this) {
            self::EFECTIVO => PaymentMethodKind::CAJA,
            self::TARJETA_DEBITO, self::TARJETA_CREDITO, self::CHEQUE, self::TRANSFERENCIA => PaymentMethodKind::BANCO,
            self::CREDITO, self::CORTESIA, self::PUNTOS => PaymentMethodKind::NO_COBRADO,
        };
    }

    /** ¿Entra dinero (a caja o a banco)? */
    public function isCollected(): bool
    {
        return $this->kind() !== PaymentMethodKind::NO_COBRADO;
    }

    /**
     * ¿La UI MUESTRA los campos de tarjeta (últimos 4 dígitos y banco)?
     *
     * Nunca fue un requisito: hay tarjetas que ya no traen los datos impresos. Los campos son
     * opcionales; lo que se capture se guarda y sale en recibo y corte.
     */
    public function capturesCard(): bool
    {
        return in_array($this, [self::TARJETA_DEBITO, self::TARJETA_CREDITO], true);
    }

    /** ¿La UI muestra el campo de referencia (SPEI o número de cheque)? Opcional. */
    public function capturesReference(): bool
    {
        return in_array($this, [self::CHEQUE, self::TRANSFERENCIA], true);
    }

    /**
     * ¿La caja puede elegirla a mano en el selector del POS?
     *
     * Puntos no: el canje entra solo por el recuadro de la tarjeta de cliente frecuente, que
     * conoce y topa el saldo. Teclearlo a mano llevaría a intentos que el servidor rechaza.
     */
    public function selectableInPos(): bool
    {
        return $this !== self::PUNTOS;
    }

    /** Clave SAT c_FormaPago para el CFDI (catálogo del SAT). */
    public function satFormaPago(): string
    {
        return match ($this) {
            self::EFECTIVO => '01',
            self::CHEQUE => '02',
            self::TRANSFERENCIA => '03',
            self::TARJETA_CREDITO => '04',
            self::TARJETA_DEBITO => '28',
            self::CREDITO => '99',   // Por definir (crédito/convenio, pago posterior)
            self::CORTESIA => '01',
            self::PUNTOS => '99',    // Por definir: el canje no es flujo de dinero (en el CFDI es descuento)
        };
    }

    /** @return string[] claves válidas (para Rule::in) */
    public static function values(): array
    {
        return array_map(fn (self $m) => $m->value, self::cases());
    }

    /** @return string[] claves de una clase */
    public static function valuesOfKind(PaymentMethodKind $kind): array
    {
        return array_values(array_map(
            fn (self $m) => $m->value,
            array_filter(self::cases(), fn (self $m) => $m->kind() === $kind),
        ));
    }

    /** Nombre por defecto de una clave (sin catálogo). Para nombres visibles usa PaymentMethodCatalog. */
    public static function labelFor(?string $value): string
    {
        return $value ? (self::tryFrom($value)?->label() ?? $value) : '';
    }
}

<?php

namespace App\Domain\Billing;

/**
 * Subconjunto práctico de catálogos del SAT para CFDI 4.0 (los más usados en un centro de imagen).
 * No pretende ser exhaustivo; cubre los casos reales. Se puede ampliar sin tocar el flujo.
 */
class SatCatalog
{
    /** c_RegimenFiscal (los más comunes para receptores). */
    public static function regimes(): array
    {
        return [
            ['value' => '601', 'label' => '601 - General de Ley Personas Morales'],
            ['value' => '603', 'label' => '603 - Personas Morales con Fines no Lucrativos'],
            ['value' => '605', 'label' => '605 - Sueldos y Salarios e Ingresos Asimilados a Salarios'],
            ['value' => '606', 'label' => '606 - Arrendamiento'],
            ['value' => '608', 'label' => '608 - Demás ingresos'],
            ['value' => '612', 'label' => '612 - Personas Físicas con Actividades Empresariales y Profesionales'],
            ['value' => '614', 'label' => '614 - Ingresos por intereses'],
            ['value' => '616', 'label' => '616 - Sin obligaciones fiscales'],
            ['value' => '621', 'label' => '621 - Incorporación Fiscal'],
            ['value' => '626', 'label' => '626 - Régimen Simplificado de Confianza (RESICO)'],
        ];
    }

    /** c_UsoCFDI (los más comunes). */
    public static function cfdiUses(): array
    {
        return [
            ['value' => 'G01', 'label' => 'G01 - Adquisición de mercancías'],
            ['value' => 'G03', 'label' => 'G03 - Gastos en general'],
            ['value' => 'D01', 'label' => 'D01 - Honorarios médicos, dentales y gastos hospitalarios'],
            ['value' => 'D07', 'label' => 'D07 - Primas por seguros de gastos médicos'],
            ['value' => 'I01', 'label' => 'I01 - Construcciones'],
            ['value' => 'P01', 'label' => 'P01 - Por definir'],
            ['value' => 'S01', 'label' => 'S01 - Sin efectos fiscales'],
            ['value' => 'CP01', 'label' => 'CP01 - Pagos'],
        ];
    }

    /** Motivos de cancelación CFDI (c_MotivoCancelacion). */
    public static function cancelMotives(): array
    {
        return [
            ['value' => '01', 'label' => '01 - Comprobante con errores con relación'],
            ['value' => '02', 'label' => '02 - Comprobante con errores sin relación'],
            ['value' => '03', 'label' => '03 - No se llevó a cabo la operación'],
            ['value' => '04', 'label' => '04 - Operación nominativa en factura global'],
        ];
    }
}

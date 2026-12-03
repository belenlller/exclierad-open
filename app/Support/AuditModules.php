<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/**
 * Módulos de la bitácora (PA-09): agrupa las acciones de `audit_log` por su prefijo para filtrar por
 * fechas, módulo y usuario.
 */
class AuditModules
{
    /** clave => [etiqueta, prefijos, excepciones] */
    public const MODULES = [
        'agenda' => ['Agenda', ['AGENDA_', 'STUDY_SCHEDULE', 'SURGERY_'], []],
        'estudios' => ['Estudios y Lista de trabajo', ['STUDY_'], ['STUDY_SCHEDULE']],
        'interpretacion' => ['Interpretación y resultados', ['INTERPRETATION_', 'RESULT_', 'NOTE_'], []],
        'caja' => ['Caja y facturación', ['POS_', 'PAYMENT_', 'CASH_', 'DISCOUNT_', 'CFDI_', 'LOYALTY_'], []],
        'pacientes' => ['Pacientes y expediente', ['PATIENT_', 'EXPEDIENTE_', 'CLINICAL_FILE_', 'CONSENT_', 'KARDEX_', 'NURSING_', 'BED_'], []],
        'portal' => ['Portal de pacientes', ['PORTAL_'], []],
        'acceso' => ['Acceso y usuarios', ['LOGIN_', 'LOGOUT', 'PASSWORD_', 'USER_', 'DEMO_'], []],
        'inventario' => ['Inventario', ['INVENTORY_', 'PURCHASE_ORDER_', 'CEYE_', 'CRASH_CART_'], []],
        'integraciones' => ['Integraciones (HL7)', ['HL7_'], []],
        'sistema' => ['Sistema y catálogos', ['SETTINGS_', 'LEGAL_', 'MARKETING_', 'REPORT_', 'PACS_', 'DOCTOR_', 'BIOPSY_'], []],
    ];

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return collect(self::MODULES)->map(fn ($m, $key) => ['value' => $key, 'label' => $m[0]])->values()->all();
    }

    public static function labelFor(string $action): string
    {
        foreach (self::MODULES as [$label, $prefixes, $except]) {
            if (in_array($action, $except, true)) {
                continue;
            }
            foreach ($prefixes as $prefix) {
                if (str_starts_with($action, $prefix)) {
                    return $label;
                }
            }
        }

        return 'Otro';
    }

    public static function apply(Builder $query, string $module): Builder
    {
        [, $prefixes, $except] = self::MODULES[$module];

        return $query->where(fn ($q) => collect($prefixes)->each(fn ($p) => $q->orWhere('action', 'like', $p.'%')))
            ->when($except !== [], fn ($q) => $q->whereNotIn('action', $except));
    }
}

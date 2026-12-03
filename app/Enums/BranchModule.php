<?php

namespace App\Enums;

use App\Support\Hemodialysis;

/**
 * Módulos que se encienden o apagan POR UNIDAD (`branches.modules`; NULL = todos). Deciden qué existe
 * en cada sede; los roles y permisos deciden quién lo usa ahí. Pacientes, Inicio y la configuración
 * son de toda la instalación y no se apagan por unidad.
 *
 * PORTAL decide si los resultados de la sede salen a los pacientes (enlaces, QR del PDF, cuenta del
 * portal). A propósito NO hay un módulo para Exclie: el enlace con Exclie hereda PORTAL; si la sede no
 * tiene portal, sus estudios no salen ni al portal ni a Exclie.
 */
enum BranchModule: string
{
    case AGENDA = 'agenda';
    case WORKLIST = 'worklist';
    case INTERPRETACION = 'interpretacion';
    case BIOPSIAS = 'biopsias';
    case CAJA = 'caja';
    case REPORTES = 'reportes';
    case INVENTARIO = 'inventario';
    case PACS = 'pacs';
    case PORTAL = 'portal';

    public function label(): string
    {
        return match ($this) {
            self::AGENDA => 'Agenda',
            self::WORKLIST => 'Lista de trabajo',
            self::INTERPRETACION => 'Interpretación (Procedimientos)',
            self::BIOPSIAS => 'Biopsias',
            self::CAJA => 'Caja (cobros, cortes, facturación, finanzas y tarjetas)',
            self::REPORTES => 'Reportes',
            self::INVENTARIO => 'Inventarios',
            self::PACS => 'Bandeja de ligado PACS',
            self::PORTAL => 'Portal de resultados (pacientes)',
        };
    }

    /**
     * ¿El módulo existe en esta instalación? Un centro de hemodiálisis no tiene portal de
     * pacientes (BM-20, decisión de producto): ahí PORTAL queda apagado en todas las unidades, diga lo que
     * diga `branches.modules`.
     */
    public function availableInInstance(): bool
    {
        return match ($this) {
            // Interruptor de la instalación PATIENT_PORTAL_ENABLED (matriz 2, renglón 4).
            self::PORTAL => ! Hemodialysis::enabled() && (bool) config('portal.patients_enabled', true),
            default => true,
        };
    }

    /** Vistas del registro (ViewRegistry) que pertenecen al módulo; `proc.*` = pestañas de Procedimientos. */
    public function viewKeys(): array
    {
        return match ($this) {
            self::AGENDA => ['menu.agenda'],
            self::WORKLIST => ['menu.worklist'],
            self::INTERPRETACION => ['menu.interpretaciones', 'menu.docencia', 'proc.*'],
            self::BIOPSIAS => ['menu.biopsias'],
            self::CAJA => ['menu.corte', 'menu.tarjetas', 'menu.facturacion', 'menu.finanzas'],
            self::REPORTES => ['menu.reportes'],
            self::INVENTARIO => ['menu.inventarios'],
            self::PACS => ['menu.pacs'],
            self::PORTAL => [], // lo ven los pacientes, no es una pantalla del personal
        };
    }

    /** Módulo al que pertenece una vista, o null si es de toda la instalación. */
    public static function forView(string $viewKey): ?self
    {
        foreach (self::cases() as $module) {
            foreach ($module->viewKeys() as $key) {
                if ($key === $viewKey || (str_ends_with($key, '.*') && str_starts_with($viewKey, substr($key, 0, -1)))) {
                    return $module;
                }
            }
        }

        return null;
    }

    /** @return list<array{value: string, label: string}> para el formulario de Catálogos */
    public static function options(): array
    {
        return array_map(fn (self $m) => ['value' => $m->value, 'label' => $m->label()], self::cases());
    }
}

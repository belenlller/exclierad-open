<?php

namespace App\Support;

use App\Enums\UserRole;

/**
 * Registro central de VISTAS activables (fuente única). Cada vista declara:
 *  - key: identificador estable (menu.* / proc.*).
 *  - label, group: para la UI del editor de permisos.
 *  - feature: flag GLOBAL del que depende (Setting); null = no depende de flag.
 *  - gate: permiso por rol existente (HandleInertiaRequests::can) que sirve de línea base.
 *  - roles: roles que la ven por DEFAULT (plantilla inicial); null = todos.
 *
 * Lo consumen: el menú (AppLayout), las pestañas de Procedimientos, el editor de
 * permisos por usuario/rol y el resolver de visibilidad (ViewAccess) + middleware view:.
 */
class ViewRegistry
{
    /** Capacidades posibles por vista. */
    public const CAPS = ['ver', 'crear', 'editar', 'eliminar'];

    /** Vistas SOLO de lectura (dashboards/reportes) o permisos especiales: solo capacidad 'ver'. */
    public const VIEW_ONLY = ['menu.inicio', 'menu.bitacora', 'menu.finanzas', 'menu.corte', 'menu.reportes', 'menu.creditos', 'menu.docencia', 'scope.todas_unidades', 'scope.todos_estudios'];

    /** Capacidades soportadas por una vista. */
    public static function capsFor(string $key): array
    {
        return in_array($key, self::VIEW_ONLY, true) ? ['ver'] : self::CAPS;
    }

    /** Todas las vistas, en orden, agrupadas para la UI. */
    public static function all(): array
    {
        $ALL = null; // roles=null → visible para todos por default

        return [
            // ── Módulos del menú lateral ─────────────────────────────────────────
            ['key' => 'menu.inicio', 'label' => 'Inicio', 'group' => 'Menú', 'feature' => null, 'gate' => null, 'roles' => $ALL],
            // `write_gate`: sin él, la vista queda en solo lectura (el radiólogo ve Agenda y Lista, PA-13).
            ['key' => 'menu.agenda', 'label' => 'Agenda', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-agenda', 'write_gate' => 'operar-agenda', 'roles' => $ALL],
            ['key' => 'menu.agenda_qx', 'label' => 'AgendaQX', 'group' => 'Menú', 'feature' => 'quirofano_enabled', 'gate' => 'ver-agenda-qx', 'roles' => $ALL],
            ['key' => 'menu.worklist', 'label' => 'Lista de Trabajo', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-worklist', 'write_gate' => 'operar-worklist', 'roles' => $ALL],
            // Recepción entra a consultar e imprimir lo aprobado (consultar-interpretaciones, solo lectura).
            ['key' => 'menu.interpretaciones', 'label' => 'Procedimientos', 'group' => 'Menú', 'feature' => null, 'gate' => 'consultar-interpretaciones', 'roles' => $ALL],
            ['key' => 'menu.pacientes', 'label' => 'Pacientes', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-pacientes', 'roles' => $ALL],
            ['key' => 'menu.catalogos', 'label' => 'Catálogos', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-catalogos', 'roles' => $ALL],
            ['key' => 'menu.dicom', 'label' => 'DICOM / Worklist', 'group' => 'Menú', 'feature' => 'worklist_enabled', 'gate' => 'gestionar-dicom', 'roles' => $ALL],
            // Interfaz HL7 v2.x (docs/HL7.md): mismo permiso de infraestructura que DICOM.
            ['key' => 'menu.hl7', 'label' => 'Integración HL7', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-dicom', 'roles' => $ALL],
            // PACS: bandeja de ligado (estudios de Orthanc dudosos o sin coincidencia).
            // `off_by_default`: apagada para todos salvo el Admin; Configuración la enciende por rol o usuario (PA-15).
            ['key' => 'menu.pacs', 'label' => 'Ligado PACS', 'group' => 'Menú', 'feature' => null, 'gate' => 'revisar-pacs', 'off_by_default' => true, 'roles' => $ALL],
            // Medios (cédula 47-53 y 6): cola de discos DICOM e importación de CD/DVD. Vista nueva sobre el gate existente.
            ['key' => 'menu.medios', 'label' => 'Discos DICOM', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-imagenes', 'roles' => $ALL],
            ['key' => 'menu.finanzas', 'label' => 'Finanzas', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-finanzas', 'roles' => $ALL, 'sensitive' => true],
            ['key' => 'menu.corte', 'label' => 'Corte de Caja', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-corte', 'roles' => $ALL, 'sensitive' => true],
            // Caja (feat/caja): tarjeta de cliente frecuente.
            // Cliente frecuente: solo si la instancia usa puntos (features.cliente_frecuente, BM-07).
            ...(\App\Domain\Loyalty\Services\LoyaltyService::enabled()
                ? [['key' => 'menu.tarjetas', 'label' => 'Tarjetas', 'group' => 'Menú', 'feature' => null, 'gate' => 'cobrar', 'roles' => $ALL]]
                : []),
            ['key' => 'menu.facturacion', 'label' => 'Facturación', 'group' => 'Menú', 'feature' => null, 'gate' => 'facturar', 'roles' => $ALL, 'sensitive' => true],
            ['key' => 'menu.config_facturacion', 'label' => 'Config. Facturación', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-facturacion', 'roles' => $ALL, 'sensitive' => true],
            ['key' => 'menu.reportes', 'label' => 'Reportes', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-reportes', 'roles' => $ALL],
            ['key' => 'menu.inventarios', 'label' => 'Inventarios', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-inventario', 'roles' => $ALL],
            ['key' => 'menu.marketing', 'label' => 'Marketing', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-marketing', 'roles' => $ALL],
            ['key' => 'menu.legales', 'label' => 'Doc. Legales', 'group' => 'Menú', 'feature' => null, 'gate' => 'gestionar-legales', 'roles' => $ALL],
            // Bitácora de solo lectura sobre audit_log (PA-09, NOM-024): solo el Administrador.
            ['key' => 'menu.bitacora', 'label' => 'Bitácora', 'group' => 'Menú', 'feature' => null, 'gate' => 'es-admin', 'roles' => $ALL, 'sensitive' => true],
            ['key' => 'menu.creditos', 'label' => 'Créditos IA', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-creditos', 'roles' => $ALL, 'sensitive' => true],
            // Hospital Escuela: tablero docente / programa Residentes Aplicados (maestros + residentes).
            ['key' => 'menu.docencia', 'label' => 'Hospital Escuela', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-docencia', 'roles' => $ALL],
            // Biopsias (procedimientos intervencionistas): su bandera está ENCENDIDA por defecto
            // (`feature_default`), a diferencia de las demás, que se apagan si falta el ajuste.
            ['key' => 'menu.biopsias', 'label' => 'Biopsias', 'group' => 'Menú', 'feature' => 'biopsias_enabled', 'feature_default' => true, 'gate' => 'ver-biopsias', 'roles' => $ALL],
            // Hemodiálisis: solo existe en la instancia que la enciende en su .env (features.hemodialisis);
            // apagada, la vista no aparece ni en el menú ni en el editor de permisos.
            ...(Hemodialysis::enabled()
                ? [['key' => 'menu.hemodialisis', 'label' => 'Hemodiálisis', 'group' => 'Menú', 'feature' => null, 'gate' => 'ver-hemodialisis', 'roles' => $ALL]]
                : []),

            // ── Pestañas de la App Procedimientos ────────────────────────────────
            // Las quirúrgicas/hospitalarias (anestesia, cirugía segura, notas Qx, enfermería y
            // expediente Qx) dependen de `expediente_qx_enabled`: apagadas en el demo RIS-PACS.
            ['key' => 'proc.interpretacion', 'label' => 'Interpretación', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'consultar-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.residente', 'label' => 'Residente (IA)', 'group' => 'Procedimientos', 'feature' => 'residente_ia_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.imagenes', 'label' => 'Imágenes (DICOM)', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.materiales', 'label' => 'Insumos consumidos', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.solicitud', 'label' => 'Datos de solicitud', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.anestesia', 'label' => 'Anestesia', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.checklist', 'label' => 'Cirugía segura', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.consentimientos', 'label' => 'Consentimientos', 'group' => 'Procedimientos', 'feature' => null, 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.notasqx', 'label' => 'Notas Qx', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.enfermeria', 'label' => 'Enfermería', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.ingreso', 'label' => 'Nota de ingreso', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.preoperatoria', 'label' => 'Nota preoperatoria', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.evoluciones', 'label' => 'Evoluciones', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.kardex', 'label' => 'Kárdex de enfermería', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            ['key' => 'proc.recetas', 'label' => 'Recetas', 'group' => 'Procedimientos', 'feature' => 'expediente_qx_enabled', 'gate' => 'ver-interpretaciones', 'roles' => $ALL],
            // Ilustración para paciente (mastografía): bandera encendida por omisión (decisión de producto, 2026-11-20).
            // Sensible: una plantilla u override solo puede QUITARLA, nunca darla a un rol sin el Gate
            // `ilustrar-mastografia` (radiólogo que interpreta y admin). La pestaña, además, solo aparece
            // en estudios con servicio de mastografía (MG).
            ['key' => 'proc.ilustracion', 'label' => 'Ilustración para paciente', 'group' => 'Procedimientos', 'feature' => \App\Http\Middleware\EnsureIlustracionEnabled::FLAG, 'feature_default' => \App\Http\Middleware\EnsureIlustracionEnabled::DEFAULT, 'gate' => 'ilustrar-mastografia', 'roles' => $ALL, 'sensitive' => true],

            // ── Alcance (permisos especiales, no son pantallas) ──────────────────
            ['key' => 'scope.todas_unidades', 'label' => 'Ver todas las unidades', 'group' => 'Alcance', 'feature' => null, 'gate' => 'ver-todas-sucursales', 'roles' => $ALL],
            // Ver TODOS los procedimientos (no solo los asignados al médico). Maestro/residente/admin por default.
            ['key' => 'scope.todos_estudios', 'label' => 'Ver todos los procedimientos', 'group' => 'Alcance', 'feature' => null, 'gate' => 'ver-todos-estudios', 'roles' => $ALL],
        ];
    }

    /** Mapa key => definición. */
    public static function byKey(): array
    {
        $out = [];
        foreach (self::all() as $v) {
            $out[$v['key']] = $v;
        }

        return $out;
    }

    /** Llaves válidas (para validación). */
    public static function keys(): array
    {
        return array_map(fn ($v) => $v['key'], self::all());
    }

    /** ¿La vista existe? */
    public static function exists(string $key): bool
    {
        return isset(self::byKey()[$key]);
    }
}

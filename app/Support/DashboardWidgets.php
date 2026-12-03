<?php

namespace App\Support;

use App\Enums\UserRole;

/**
 * Catálogo central de widgets del tablero (fuente única). Cada widget declara:
 *  - key: identificador estable.
 *  - label / desc: para la UI y el editor.
 *  - type: 'kpi' (número), 'list' (lista clicable) o 'chart' (gráfica).
 *  - chart: subtipo si type=chart ('line'|'donut'|'bar').
 *  - icon: nombre de icono Lucide.
 *  - group: agrupador para el editor (Clínico, Caja, Dirección, Inventario, Docencia, Quirófano).
 *  - roles: roles que lo ven POR DEFAULT (el admin puede cambiar el default; el usuario puede ajustarlo).
 *  - gate: permiso que exige el widget (los de dinero); sin él no se ofrece ni se calcula.
 *  - size: ancho en el grid ('sm' 1/4, 'md' 1/2, 'lg' full).
 *  - link: ruta a la que navega (para listas/kpis), opcional.
 *
 * Lo consumen: DashboardWidgetService (datos), DashboardController (resolución), Dashboard.vue (render)
 * y el editor de Configuración (defaults por rol).
 */
class DashboardWidgets
{
    /** Catálogo con la terminología de la instancia: etiquetas sustituidas y sin los widgets que no aplican. */
    public static function all(): array
    {
        $hidden = Terms::hiddenWidgets();

        return array_values(array_map(fn (array $w) => [
            ...$w,
            'label' => Terms::text("widget.{$w['key']}.label", $w['label']),
            'desc' => Terms::text("widget.{$w['key']}.desc", $w['desc']),
            // El destino también cambia por perfil (en hemodiálisis no hay bandeja de Procedimientos).
            ...(isset($w['link']) ? ['link' => Terms::text("widget.{$w['key']}.link", $w['link'])] : []),
        ], array_filter(self::catalog(), fn (array $w) => ! in_array($w['key'], $hidden, true))));
    }

    private static function catalog(): array
    {
        // Atajos de roles para los defaults.
        $ADMINS = [UserRole::ADMIN->value, UserRole::ADMINISTRATIVO->value];
        $RECEPCION = [UserRole::RECEPCION->value, UserRole::TECNICO->value];
        $MEDICOS = [UserRole::MEDICO->value, UserRole::DOCTOR_EXTERNO->value];
        $DOCENTES = [UserRole::RADIOLOGO_MAESTRO->value, UserRole::RADIOLOGO_RESIDENTE->value];
        $CLINICOS = array_merge($MEDICOS, $DOCENTES);
        // Capturista (BX-22): su tablero arranca con la operación del día y lo capturado, sin dinero.
        $CAP = [UserRole::CAPTURISTA->value];
        // Cuentas externas (AccountScope: Dependencia, MF-04; Médico referente, MF-03): solo sus propios estudios. Sus widgets llevan
        // `account` y son los ÚNICOS que se les ofrecen; a las demás cuentas no se les ofrecen.
        $CUENTA = array_map(fn (UserRole $r) => $r->value, AccountScope::roles());

        return [
            // ───────────── KPIs CLÍNICOS ─────────────
            ['key' => 'pendientes_interpretar', 'label' => 'Pendientes de interpretar', 'desc' => 'Estudios en proceso o revisión sin aprobar', 'type' => 'kpi', 'icon' => 'FileClock', 'group' => 'Clínico', 'roles' => array_merge($ADMINS, $CLINICOS), 'size' => 'sm', 'link' => '/interpretations'],
            ['key' => 'interpretados_hoy', 'label' => 'Interpretados hoy', 'desc' => 'Estudios aprobados/firmados hoy', 'type' => 'kpi', 'icon' => 'FileCheck2', 'group' => 'Clínico', 'roles' => array_merge($ADMINS, $CLINICOS), 'size' => 'sm'],
            ['key' => 'en_revision', 'label' => 'En revisión', 'desc' => 'Con borrador, pendientes de firma', 'type' => 'kpi', 'icon' => 'FileEdit', 'group' => 'Clínico', 'roles' => array_merge($ADMINS, $MEDICOS), 'size' => 'sm', 'link' => '/interpretations'],
            ['key' => 'para_entrega', 'label' => 'Para entrega', 'desc' => 'Aprobados sin entregar al paciente', 'type' => 'kpi', 'icon' => 'PackageCheck', 'group' => 'Clínico', 'roles' => array_merge($ADMINS, $RECEPCION, $MEDICOS), 'size' => 'sm', 'link' => '/main'],
            ['key' => 'mis_asignados', 'label' => 'Mis estudios asignados', 'desc' => 'Donde soy el radiólogo/técnico asignado', 'type' => 'kpi', 'icon' => 'UserCheck', 'group' => 'Clínico', 'roles' => array_merge($MEDICOS, [UserRole::TECNICO->value]), 'size' => 'sm', 'link' => '/interpretations'],

            // ───────────── CUENTAS EXTERNAS (Dependencia) ─────────────
            ['key' => 'cuenta_en_proceso', 'account' => true, 'label' => 'Estudios en proceso', 'desc' => 'Mis estudios que aún no tienen resultado aprobado', 'type' => 'kpi', 'icon' => 'FileClock', 'group' => 'Clínico', 'roles' => $CUENTA, 'size' => 'sm', 'link' => '/interpretations'],
            ['key' => 'cuenta_aprobados_periodo', 'account' => true, 'label' => 'Resultados del periodo', 'desc' => 'Mis estudios con resultado aprobado en el periodo', 'type' => 'kpi', 'icon' => 'FileCheck2', 'group' => 'Clínico', 'roles' => $CUENTA, 'size' => 'sm', 'link' => '/interpretations'],
            ['key' => 'lista_cuenta_resultados', 'account' => true, 'label' => 'Últimos resultados', 'desc' => 'Mis estudios con resultado aprobado', 'type' => 'list', 'icon' => 'FileCheck2', 'group' => 'Clínico', 'roles' => $CUENTA, 'size' => 'md', 'link' => '/interpretations'],

            // ───────────── KPIs CAJA / RECEPCIÓN ─────────────
            ['key' => 'estudios_hoy', 'label' => 'Estudios hoy', 'desc' => 'Registrados en la fecha actual', 'type' => 'kpi', 'icon' => 'ClipboardList', 'group' => 'Caja', 'roles' => array_merge($ADMINS, $RECEPCION, $CAP), 'size' => 'sm', 'link' => '/main'],
            ['key' => 'recaudacion_hoy', 'gate' => 'cobrar', 'label' => 'Recaudación hoy', 'desc' => 'Dinero ingresado hoy (c/IVA)', 'type' => 'kpi', 'icon' => 'Banknote', 'group' => 'Caja', 'roles' => array_merge($ADMINS, $RECEPCION), 'size' => 'sm'],
            ['key' => 'por_cobrar', 'gate' => 'cobrar', 'label' => 'Por cobrar', 'desc' => 'Monto pendiente de cobro', 'type' => 'kpi', 'icon' => 'CircleDollarSign', 'group' => 'Caja', 'roles' => array_merge($ADMINS, $RECEPCION), 'size' => 'sm', 'link' => '/main'],
            ['key' => 'citas_hoy', 'label' => 'Citas de hoy', 'desc' => 'Estudios agendados para hoy', 'type' => 'kpi', 'icon' => 'CalendarClock', 'group' => 'Caja', 'roles' => array_merge($ADMINS, $RECEPCION, $CAP), 'size' => 'sm', 'link' => '/agenda'],
            ['key' => 'pacientes_total', 'label' => 'Pacientes registrados', 'desc' => 'Total histórico de pacientes', 'type' => 'kpi', 'icon' => 'Users', 'group' => 'Caja', 'roles' => array_merge($ADMINS, $RECEPCION, $CAP), 'size' => 'sm', 'link' => '/patients'],

            // ───────────── KPIs DIRECCIÓN / ADMIN ─────────────
            ['key' => 'descuentos_periodo', 'gate' => 'ver-finanzas', 'label' => 'Descuentos del periodo', 'desc' => 'Descuentos aplicados', 'type' => 'kpi', 'icon' => 'TicketPercent', 'group' => 'Dirección', 'roles' => $ADMINS, 'size' => 'sm'],
            ['key' => 'cancelados_periodo', 'label' => 'Estudios cancelados', 'desc' => 'Cancelados en el periodo', 'type' => 'kpi', 'icon' => 'Ban', 'group' => 'Dirección', 'roles' => $ADMINS, 'size' => 'sm'],
            ['key' => 'retrasos', 'label' => 'En retraso', 'desc' => 'Aprobados sin entregar > 3 días hábiles', 'type' => 'kpi', 'icon' => 'AlarmClock', 'group' => 'Dirección', 'roles' => array_merge($ADMINS, $RECEPCION), 'size' => 'sm', 'link' => '/main'],

            // ───────────── KPIs INVENTARIO ─────────────
            ['key' => 'materiales_bajo_stock', 'label' => 'Materiales bajo stock', 'desc' => 'Por debajo del mínimo', 'type' => 'kpi', 'icon' => 'PackageMinus', 'group' => 'Inventario', 'roles' => array_merge($ADMINS, [UserRole::TECNICO->value]), 'size' => 'sm', 'link' => '/inventory'],

            // ───────────── KPIs DOCENCIA ─────────────
            ['key' => 'residentes_activos', 'label' => 'Residentes activos', 'desc' => 'Inscritos en el programa', 'type' => 'kpi', 'icon' => 'GraduationCap', 'group' => 'Docencia', 'roles' => array_merge($ADMINS, [UserRole::RADIOLOGO_MAESTRO->value]), 'size' => 'sm', 'link' => '/docencia'],
            ['key' => 'practicas_por_calificar', 'label' => 'Prácticas por calificar', 'desc' => 'Prácticas de residentes sin calificación', 'type' => 'kpi', 'icon' => 'Star', 'group' => 'Docencia', 'roles' => [UserRole::RADIOLOGO_MAESTRO->value, UserRole::ADMIN->value], 'size' => 'sm', 'link' => '/interpretations'],

            // ───────────── LISTAS ─────────────
            ['key' => 'lista_pendientes_interpretar', 'label' => 'Lista · pendientes de interpretar', 'desc' => 'Estudios esperando interpretación', 'type' => 'list', 'icon' => 'FileClock', 'group' => 'Clínico', 'roles' => array_merge($ADMINS, $CLINICOS), 'size' => 'md', 'link' => '/interpretations'],
            ['key' => 'lista_por_cobrar', 'gate' => 'cobrar', 'label' => 'Lista · por cobrar', 'desc' => 'Estudios con pago pendiente', 'type' => 'list', 'icon' => 'CircleDollarSign', 'group' => 'Caja', 'roles' => array_merge($ADMINS, $RECEPCION), 'size' => 'md', 'link' => '/main'],
            ['key' => 'lista_para_entrega', 'label' => 'Lista · para entrega', 'desc' => 'Aprobados listos para enviar', 'type' => 'list', 'icon' => 'PackageCheck', 'group' => 'Caja', 'roles' => array_merge($ADMINS, $RECEPCION), 'size' => 'md', 'link' => '/main'],
            ['key' => 'pacientes_recientes', 'label' => 'Pacientes recientes', 'desc' => 'Últimos pacientes registrados', 'type' => 'list', 'icon' => 'UserPlus', 'group' => 'Caja', 'roles' => array_merge($ADMINS, $RECEPCION, $CAP), 'size' => 'md', 'link' => '/patients'],
            ['key' => 'estudios_recientes', 'label' => 'Estudios recientes', 'desc' => 'Últimos estudios registrados', 'type' => 'list', 'icon' => 'ClipboardList', 'group' => 'Caja', 'roles' => array_merge($ADMINS, $RECEPCION, $MEDICOS, $CAP), 'size' => 'md'],

            // ───────────── GRÁFICAS ─────────────
            ['key' => 'estudios_dia', 'label' => 'Estudios por día', 'desc' => 'Volumen registrado en el periodo (barras)', 'type' => 'chart', 'chart' => 'bardays', 'icon' => 'BarChart3', 'group' => 'Dirección', 'roles' => array_merge($ADMINS, $RECEPCION), 'size' => 'md'],
            ['key' => 'ingresos_dia', 'gate' => 'ver-finanzas', 'label' => 'Ingresos cobrados por día', 'desc' => 'Tendencia de cobro (línea)', 'type' => 'chart', 'chart' => 'line', 'icon' => 'TrendingUp', 'group' => 'Dirección', 'roles' => $ADMINS, 'size' => 'md'],
            ['key' => 'demanda_modalidad', 'label' => 'Demanda por modalidad', 'desc' => 'Estudios por modalidad (dona)', 'type' => 'chart', 'chart' => 'donut', 'icon' => 'PieChart', 'group' => 'Dirección', 'roles' => array_merge($ADMINS, $MEDICOS), 'size' => 'md'],
            ['key' => 'recaudacion_unidad', 'gate' => 'ver-finanzas', 'label' => 'Recaudación y estudios por unidad', 'desc' => 'Comparativo por unidad (barras)', 'type' => 'chart', 'chart' => 'bar', 'icon' => 'Building2', 'group' => 'Dirección', 'roles' => $ADMINS, 'size' => 'md'],
            // Matriz 2, renglón 46: índice de productividad del usuario (configurable por persona y tipo de usuario).
            ['key' => 'indice_productividad', 'label' => 'Mi índice de productividad', 'desc' => 'Citados, registrados, iniciados y demás estados de hoy (barras, configurable)', 'type' => 'chart', 'chart' => 'productivity', 'icon' => 'Activity', 'group' => 'Clínico', 'roles' => array_merge($ADMINS, $RECEPCION, $CLINICOS, $CAP), 'size' => 'md'],
            ['key' => 'productividad_radiologo', 'label' => 'Productividad por radiólogo', 'desc' => 'Estudios interpretados por médico (barras)', 'type' => 'chart', 'chart' => 'bar', 'icon' => 'Activity', 'group' => 'Dirección', 'roles' => array_merge($ADMINS, [UserRole::RADIOLOGO_MAESTRO->value]), 'size' => 'lg'],
        ];
    }

    /** Mapa key => definición. */
    public static function byKey(): array
    {
        $out = [];
        foreach (self::all() as $w) {
            $out[$w['key']] = $w;
        }
        return $out;
    }

    public static function keys(): array
    {
        return array_map(fn ($w) => $w['key'], self::all());
    }

    /**
     * Widgets que el usuario puede tener: los de dinero piden su permiso (`gate`), así que quien no cobra
     * (el técnico, como en el sistema anterior) no ve recaudación ni por cobrar aunque los active.
     * Todos los widgets con `gate` son de dinero: en una unidad activa sin caja no se ofrecen (BX-18).
     */
    public static function allowedFor(\App\Models\User $user, ?int $branchId = null): array
    {
        $sinCaja = \App\Models\Branch::lacksCaja($branchId);
        // MF-04: la cuenta externa solo tiene sus widgets acotados; los demás calculan sobre todo el centro.
        $externa = AccountScope::restricted($user);

        return array_values(array_filter(self::all(),
            fn ($w) => (! empty($w['account'])) === $externa
                && (empty($w['gate']) || (! $sinCaja && \Illuminate\Support\Facades\Gate::forUser($user)->allows($w['gate'])))));
    }

    /** Keys que ve un rol POR DEFAULT (según el catálogo). */
    public static function defaultForRole(int $roleValue): array
    {
        $out = [];
        foreach (self::all() as $w) {
            if (in_array($roleValue, $w['roles'], true)) {
                $out[] = $w['key'];
            }
        }
        return $out;
    }
}

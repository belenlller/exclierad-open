<?php

/*
|--------------------------------------------------------------------------
| Hemodiálisis (módulo de instancia: config/features.php → hemodialisis)
|--------------------------------------------------------------------------
|
| Reglas de operación del centro. Aquí no hay datos de ningún paciente.
|
*/

return [

    // Turnos del día (los 7 días de la semana): número => inicio-fin, en hora local.
    // HD_TURNOS los sustituye todos: "07:30-11:30,12:00-16:00,16:00-20:00".
    'turnos' => (function () {
        $raw = (string) env('HD_TURNOS', '07:30-11:30,12:00-16:00,16:00-20:00');
        $out = [];
        foreach (array_values(array_filter(array_map('trim', explode(',', $raw)))) as $i => $range) {
            [$start, $end] = array_pad(array_map('trim', explode('-', $range, 2)), 2, null);
            $out[$i + 1] = ['inicio' => $start, 'fin' => $end];
        }

        return $out;
    })(),

    // Un tipo de estudio es SESIÓN de hemodiálisis si su nombre contiene este texto (sin distinguir
    // mayúsculas). Así se reconocen también las sesiones registradas como estudio fuera del módulo,
    // cuando el catálogo mezcla sesiones, medicamentos y traslados en la misma modalidad.
    'tipo_sesion' => env('HD_TIPO_SESION', 'hemodi'),

    // Un esquema genera sesiones por un periodo de hasta tantos días...
    'max_dias_esquema' => (int) env('HD_MAX_DIAS_ESQUEMA', 186),

    // ...y puede empezar hasta tantos días atrás (para capturar sesiones ya dadas).
    'dias_atras' => (int) env('HD_DIAS_ATRAS', 31),

];

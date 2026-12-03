<?php

/*
|--------------------------------------------------------------------------
| Módulos por instancia (se encienden en el .env de cada instalación)
|--------------------------------------------------------------------------
|
| A diferencia de las banderas en `settings` (que el administrador cambia desde Configuración),
| estas dependen de QUÉ centro es la instalación y no se muestran en ninguna pantalla: apagadas,
| sus rutas responden 404 y su menú, sus permisos y sus pestañas no existen.
|
| Después de cambiar una en el .env del servidor: `php artisan config:clear` (o `config:cache`).
|
*/

return [

    // Hemodiálisis: agenda por turnos con sesiones recurrentes, nota de sesión y su impreso.
    // Solo para la instancia de un centro de hemodiálisis (FEATURE_HEMODIALISIS=true).
    'hemodialisis' => (bool) env('FEATURE_HEMODIALISIS', false),

    // Tarjeta de cliente frecuente (puntos por cobro de Público en General): POS, nota de venta,
    // /tarjetas, pestaña del expediente y portal. Encendida por omisión; una instancia que no usa
    // puntos la apaga con FEATURE_CLIENTE_FRECUENTE=false (los movimientos ya registrados se conservan).
    'cliente_frecuente' => (bool) env('FEATURE_CLIENTE_FRECUENTE', true),

];

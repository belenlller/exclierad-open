<?php

/*
|--------------------------------------------------------------------------
| Módulos opcionales por instalación
|--------------------------------------------------------------------------
|
| Módulos quirúrgicos/hospitalarios (quirófano y AgendaQX, expediente quirúrgico, CEYE, camas y
| carro rojo, inventario avanzado). En el demo de RIS-PACS están APAGADOS (banderas en `settings`,
| por defecto false) y además OCULTOS de Configuración. El código se conserva: se reutilizará
| para el módulo de Biopsias. MODULES_SURGICAL_VISIBLE=true vuelve a mostrar sus interruptores.
|
*/

return [
    'surgical_visible' => (bool) env('MODULES_SURGICAL_VISIBLE', false),
];

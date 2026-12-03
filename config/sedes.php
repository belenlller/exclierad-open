<?php

/*
|--------------------------------------------------------------------------
| Sedes (unidades) y PACS
|--------------------------------------------------------------------------
|
| El ligado PACS elige la unidad de cada estudio DICOM por el código de sede del AccessionNumber
| («ABC-12345-6»; los códigos de cada unidad se capturan en Catálogos → Unidades) y, si no trae código,
| por el equipo que lo hizo (Catálogos → DICOM / Worklist). Equipo desconocido → revisión.
| `pacs_sin_codigo_hasta` es solo un respaldo, APAGADO por omisión: con una fecha, un estudio sin código
| y de equipo desconocido hasta ese día (inclusive) se liga contra la unidad principal.
| Mientras ninguna unidad tenga códigos capturados, nada de esto aplica (ligado sin sede).
|
*/

return [
    'pacs_sin_codigo_hasta' => env('PACS_SIN_CODIGO_HASTA'),
];

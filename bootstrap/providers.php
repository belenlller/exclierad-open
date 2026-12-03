<?php

use App\Providers\AppServiceProvider;
use App\Providers\Hl7ServiceProvider;

return [
    AppServiceProvider::class,
    App\Providers\DicomServiceProvider::class,
    Hl7ServiceProvider::class, // interfaz HL7 v2.x (docs/HL7.md)
    App\Providers\ColaboracionServiceProvider::class, // colaboración en tiempo real (docs/COLABORACION.md)
];

<?php

namespace App\Providers;

use App\Domain\Hl7\Outbound\Hl7Observers;
use Illuminate\Support\ServiceProvider;

/** Interfaz HL7 v2.x (docs/HL7.md): disparadores de la salida (ORU al aprobar, ORM al cambiar de estado). */
class Hl7ServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Hl7Observers::register();
    }
}

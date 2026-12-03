<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/**
 * BX-23: al desplegar, la licencia y el responsable sanitario de la marca pasan a la fila de la sede
 * principal si está vacía (rad:sanitarios-desde-marca; nunca pisa lo capturado). Desde ahí el PDF de
 * la Matriz lee su fila como las demás sedes y el aviso de vencimiento funciona cuando el Admin capture la
 * vigencia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Artisan::call('rad:sanitarios-desde-marca');
    }

    public function down(): void
    {
        // Sin reversa automática: los datos ya forman parte de la sede y se editan en Configuración › Empresa.
    }
};

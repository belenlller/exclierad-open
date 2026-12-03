<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Demostración de UN PROSPECTO (la corre `demo:montar <slug>` sobre la base propia del demo).
 *
 * Es la misma base de demostración de `DatabaseSeeder` —banderas, catálogos neutros, cuentas por
 * rol, emisor de pruebas y pacientes/estudios ficticios— con dos piezas cambiadas por las del
 * paquete del prospecto: el catálogo (sus sucursales, modalidades y estudios) y los equipos.
 * Se sustituyen en el contenedor para no duplicar la lista de `DatabaseSeeder`; cualquier seeder
 * que se le agregue ahí corre también aquí.
 */
class ProspectoDemoSeeder extends Seeder
{
    public function run(): void
    {
        $paquete = ProspectoCatalogSeeder::package();
        $this->command?->info('Demo de prospecto: '.$paquete['marca']['clinic_name']);

        app()->bind(DemoCatalogSeeder::class, ProspectoCatalogSeeder::class);
        app()->bind(EquipmentSeeder::class, ProspectoEquipmentSeeder::class);

        $this->call(DatabaseSeeder::class);
    }
}

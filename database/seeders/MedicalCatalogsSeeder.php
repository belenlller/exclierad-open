<?php

namespace Database\Seeders;

use App\Models\MedicalCatalog;
use App\Support\CieCatalogLoader;
use Illuminate\Database\Seeder;

/**
 * Siembra los catálogos oficiales de diagnósticos que la instalación haya puesto en database/data/: el CIE-11
 * (cie11.csv) y el CIE-10 (cie10.csv). Ninguno viene en el repositorio: el CIE-11 es de la OMS con licencia
 * CC BY-ND 3.0 IGO y el CIE-10, de terceros (ver THIRD-PARTY-NOTICES.md y README, «Catálogos de diagnósticos»).
 * Sin el archivo, el seeder dice de dónde obtenerlo y sigue; la instalación funciona con los diagnósticos
 * personales de cada médico. También se cargan con `php artisan catalogos:cargar-cie <CIE10|CIE11> <archivo.csv>`.
 *
 * Idempotente por tipo: si ya está cargado el mismo número de códigos, no se repite; si quedó a medias,
 * se vuelve a cargar limpio. Nunca toca los diagnósticos PERSONAL de los médicos.
 */
class MedicalCatalogsSeeder extends Seeder
{
    public const FILES = ['CIE10' => 'cie10.csv', 'CIE11' => 'cie11.csv'];

    /** Lo que se avisa cuando falta el archivo: por qué no viene y de dónde obtenerlo. */
    public const MISSING = [
        'CIE10' => 'MedicalCatalogsSeeder: el CIE-10 no viene en el repositorio (derechos de terceros); no se carga. '
            .'Obténgalo de la fuente oficial de su autoridad sanitaria o de la OMS/OPS, según su licencia, y cárguelo con '
            .'php artisan catalogos:cargar-cie CIE10 <archivo.csv> (ver README, «Catálogos de diagnósticos»).',
        'CIE11' => 'MedicalCatalogsSeeder: el CIE-11 no viene en el repositorio (OMS, licencia CC BY-ND 3.0 IGO); no se carga. '
            .'Descárguelo de https://icd.who.int (archivo «SimpleTabulation-ICD-11-MMS-es»), conviértalo a CSV de dos '
            .'columnas (código, título) y déjelo en database/data/cie11.csv o cárguelo con '
            .'php artisan catalogos:cargar-cie CIE11 <archivo.csv> (ver README, «Catálogos de diagnósticos»).',
    ];

    public function run(): void
    {
        foreach (self::FILES as $type => $file) {
            $path = database_path('data/'.$file);
            if (! is_file($path)) {
                $this->command?->warn(self::MISSING[$type]);

                continue;
            }

            ['rows' => $rows] = CieCatalogLoader::read($path);
            $loaded = MedicalCatalog::ofType($type)->whereNull('user_id')->count();
            if ($loaded === count($rows)) {
                $this->command?->warn("MedicalCatalogsSeeder: {$type} ya cargado ({$loaded} códigos); no se repite.");

                continue;
            }

            $stats = CieCatalogLoader::load($type, $rows, replace: true);
            $this->command?->info("MedicalCatalogsSeeder: {$type} → {$stats['nuevos']} códigos.");
        }
    }
}

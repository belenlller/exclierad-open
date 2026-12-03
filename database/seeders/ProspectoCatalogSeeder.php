<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Modality;
use App\Models\Payer;
use App\Models\PriceList;
use App\Models\StudyType;
use RuntimeException;

/**
 * Catálogo del demo de un prospecto, tomado de su paquete (`config/brands/<DEMO_SLUG>.json`):
 * sus sucursales reales (dirección pública), las modalidades que anuncia y un catálogo estándar
 * de estudios con precios ILUSTRATIVOS sin IVA. Nada viene de un cliente.
 *
 * Convenios: los genéricos de la demostración (`DemoCatalogSeeder::PAYERS`), con su tarifa como
 * factor sobre Público en General, igual que el catálogo neutro.
 * Idempotente (firstOrCreate) y no destructivo, como el seeder al que sustituye.
 */
class ProspectoCatalogSeeder extends DemoCatalogSeeder
{
    /** Paquete del demo en curso. */
    public static function package(): array
    {
        $slug = (string) env('DEMO_SLUG', '');
        $ruta = config_path("brands/{$slug}.json");
        if ($slug === '' || ! is_file($ruta)) {
            throw new RuntimeException("Sin paquete de prospecto (DEMO_SLUG={$slug}). Monta el demo con demo:montar.");
        }

        return json_decode(file_get_contents($ruta), true, flags: JSON_THROW_ON_ERROR);
    }

    public function run(): void
    {
        if ($this->skipWhenClinicLive()) {
            return;
        }

        $p = self::package();

        foreach ($p['sucursales'] as $s) {
            Branch::firstOrCreate(['name' => $s['nombre']], ['address' => $s['direccion']]);
        }

        $modalities = [];
        foreach ($p['modalidades'] as $m) {
            $modalities[$m['code']] = Modality::firstOrCreate(['code' => $m['code']], ['name' => $m['name']]);
        }

        $payers = [];
        foreach (array_keys(self::PAYERS) as $name) {
            $payers[$name] = Payer::firstOrCreate(['name' => $name], ['active' => true]);
        }

        foreach ($p['estudios'] as $e) {
            $type = StudyType::firstOrCreate(
                ['name' => $e['nombre'], 'modality_id' => $modalities[$e['modalidad']]->id],
                ['is_interpretable' => (bool) $e['interpretable'], 'active' => true],
            );

            foreach (self::PAYERS as $payerName => $factor) {
                PriceList::firstOrCreate(
                    ['study_type_id' => $type->id, 'payer_id' => $payers[$payerName]->id],
                    ['price' => round($e['precio_publico_sin_iva'] * $factor / 10) * 10],
                );
            }
        }
    }
}

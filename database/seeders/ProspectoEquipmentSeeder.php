<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Equipment;
use App\Models\Modality;

/**
 * Equipos/salas FICTICIOS del demo de un prospecto, armados con sus sucursales y modalidades:
 * la primera sucursal lleva un equipo por modalidad (dos de ultrasonido); las demás, rayos X y
 * ultrasonido si el prospecto los tiene, o su primera modalidad. AE Titles genéricos derivados
 * del slug (máx. 16). Idempotente, como el seeder al que sustituye.
 */
class ProspectoEquipmentSeeder extends EquipmentSeeder
{
    public function run(): void
    {
        if ($this->skipWhenClinicLive()) {
            return;
        }

        $p = ProspectoCatalogSeeder::package();
        $codes = array_column($p['modalidades'], 'code');
        $prefix = substr(strtoupper(preg_replace('/[^a-z0-9]/', '', $p['slug'])), 0, 7);

        foreach ($p['sucursales'] as $i => $s) {
            $branch = Branch::where('name', $s['nombre'])->first();
            if (! $branch) {
                continue;
            }

            $own = $i === 0 ? $codes : (array_values(array_intersect(['RX', 'US'], $codes)) ?: [$codes[0]]);
            $rows = [];
            foreach ($own as $code) {
                $count = $i === 0 && $code === 'US' ? 2 : 1;
                for ($n = 1; $n <= $count; $n++) {
                    $rows[] = ["{$code}-{$n}", $code, $prefix.($i + 1)."_{$code}{$n}"];
                }
            }

            foreach ($rows as $j => [$name, $code, $aeTitle]) {
                $modality = Modality::where('code', $code)->first();
                if (! $modality) {
                    continue;
                }

                Equipment::firstOrCreate(
                    ['branch_id' => $branch->id, 'name' => $name],
                    [
                        'modality_id' => $modality->id,
                        'code' => $name,
                        'ae_title' => substr($aeTitle, 0, 16),
                        'capacity' => 1,
                        'sort_order' => ($j + 1) * 10,
                        'active' => true,
                    ],
                );
            }
        }
    }
}

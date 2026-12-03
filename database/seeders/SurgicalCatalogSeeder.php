<?php

namespace Database\Seeders;

use App\Models\Material;
use App\Models\Modality;
use App\Models\Payer;
use App\Models\PriceList;
use App\Models\StudyType;
use Database\Seeders\Concerns\SkipsWhenClinicLive;
use Illuminate\Database\Seeder;

/**
 * Catálogo quirúrgico (multimodal): modalidad Cirugía + servicios demo con
 * precios y BOM de insumos. **Idempotente** (firstOrCreate): corre en prod de
 * pruebas con SEED_CATALOGS=true sin duplicar. Sin PHI.
 */
class SurgicalCatalogSeeder extends Seeder
{
    use SkipsWhenClinicLive;

    public function run(): void
    {
        if ($this->skipWhenClinicLive()) {
            return;
        }

        // 1. Modalidad Cirugía (la "modalidad" multimodal: QX junto a TAC/RM/RX/USG).
        $qx = Modality::firstOrCreate(['code' => 'QX'], ['name' => 'Cirugía']);

        // 2. Insumos base (kardex) para poder armar BOMs demo.
        $materials = [];
        foreach ([
            ['name' => 'Guantes estériles par', 'measure_unit' => 'par', 'cost' => 18.00],
            ['name' => 'Gasas estériles 10x10', 'measure_unit' => 'paquete', 'cost' => 35.00],
            ['name' => 'Jeringa 10 ml', 'measure_unit' => 'pieza', 'cost' => 8.50],
            ['name' => 'Sutura nylon 4-0', 'measure_unit' => 'pieza', 'cost' => 95.00],
            ['name' => 'Lidocaína 2% 50 ml', 'measure_unit' => 'frasco', 'cost' => 60.00],
        ] as $m) {
            $materials[$m['name']] = Material::firstOrCreate(
                ['name' => $m['name']],
                [...$m, 'min_quantity' => 5, 'active' => true],
            );
        }

        // 3. Servicios quirúrgicos demo + precio "Público en General" + BOM.
        $publico = Payer::where('name', 'like', '%Público%')->first() ?? Payer::first();

        $services = [
            ['name' => 'Blefaroplastia superior', 'price' => 18500.00,
                'bom' => ['Guantes estériles par' => 4, 'Gasas estériles 10x10' => 2, 'Sutura nylon 4-0' => 2, 'Lidocaína 2% 50 ml' => 1]],
            ['name' => 'Rinoplastia funcional', 'price' => 45000.00,
                'bom' => ['Guantes estériles par' => 6, 'Gasas estériles 10x10' => 4, 'Sutura nylon 4-0' => 3]],
            ['name' => 'Liposucción de abdomen', 'price' => 52000.00,
                'bom' => ['Guantes estériles par' => 6, 'Gasas estériles 10x10' => 6, 'Jeringa 10 ml' => 4]],
            ['name' => 'Retiro de puntos / curación menor', 'price' => 450.00,
                'bom' => ['Guantes estériles par' => 1, 'Gasas estériles 10x10' => 1]],
        ];

        foreach ($services as $svc) {
            $studyType = StudyType::firstOrCreate(
                ['name' => $svc['name'], 'modality_id' => $qx->id],
                ['is_interpretable' => false, 'active' => true], // la cirugía no lleva "interpretación" radiológica
            );

            if ($publico) {
                PriceList::firstOrCreate(
                    ['study_type_id' => $studyType->id, 'payer_id' => $publico->id],
                    ['price' => $svc['price']],
                );
            }

            // BOM (sync sin detach para no pisar ajustes manuales del administrador).
            $attach = [];
            foreach ($svc['bom'] as $materialName => $qty) {
                if (isset($materials[$materialName])) {
                    $attach[$materials[$materialName]->id] = ['quantity' => $qty];
                }
            }
            $studyType->materials()->syncWithoutDetaching($attach);
        }
    }
}

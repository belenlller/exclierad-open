<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Equipment;
use App\Models\Modality;
use Database\Seeders\Concerns\SkipsWhenClinicLive;
use Illuminate\Database\Seeder;

/**
 * Equipos/salas FICTICIOS de demostración (recurso de la agenda y nodos DICOM de la worklist).
 * Nombres y AE Titles genéricos. **Idempotente** (`firstOrCreate` por unidad+nombre) y sin PHI.
 * Si falta el catálogo base (unidad o modalidad), no fuerza nada.
 */
class EquipmentSeeder extends Seeder
{
    use SkipsWhenClinicLive;

    /** Unidad → [nombre, código de modalidad, AE Title DICOM (máx. 16)]. */
    public const ROWS = [
        'Sucursal Centro' => [
            ['TC-1', 'TC', 'CENTRO_TC1'],
            ['RM-1', 'RM', 'CENTRO_RM1'],
            ['RX-1', 'RX', 'CENTRO_RX1'],
            ['US-1', 'US', 'CENTRO_US1'],
            ['US-2', 'US', 'CENTRO_US2'],
            ['MG-1', 'MG', 'CENTRO_MG1'],
            ['DO-1', 'DO', 'CENTRO_DO1'],
        ],
        'Sucursal Norte' => [
            ['RX-1', 'RX', 'NORTE_RX1'],
            ['US-1', 'US', 'NORTE_US1'],
            ['MG-1', 'MG', 'NORTE_MG1'],
        ],
        'Unidad Móvil' => [
            ['RX-M1', 'RX', 'MOVIL_RX1'],
            ['US-M1', 'US', 'MOVIL_US1'],
        ],
    ];

    public function run(): void
    {
        if ($this->skipWhenClinicLive()) {
            return;
        }

        foreach (self::ROWS as $branchName => $rows) {
            $branch = Branch::where('name', $branchName)->first();
            if (! $branch) {
                continue;
            }

            foreach ($rows as $i => [$name, $code, $aeTitle]) {
                $modality = Modality::where('code', $code)->first();
                if (! $modality) {
                    continue;
                }

                Equipment::firstOrCreate(
                    ['branch_id' => $branch->id, 'name' => $name],
                    [
                        'modality_id' => $modality->id,
                        'code' => $name,
                        'ae_title' => $aeTitle,
                        'capacity' => 1,
                        'sort_order' => ($i + 1) * 10,
                        'active' => true,
                    ],
                );
            }
        }
    }
}

<?php

namespace Database\Seeders;

use App\Models\DiscountReason;
use Illuminate\Database\Seeder;

/**
 * Motivos de descuento iniciales (gestionables por admin). Idempotente (firstOrCreate por nombre):
 * seguro en SEED_CATALOGS en cada deploy.
 */
class DiscountReasonSeeder extends Seeder
{
    public function run(): void
    {
        $reasons = [
            'Cortesía',
            'Descuento Familiar Empleado',
            'Cupón',
            'Promoción Marketing',
            'Campaña',
        ];

        foreach ($reasons as $i => $name) {
            DiscountReason::firstOrCreate(
                ['name' => $name],
                ['active' => true, 'sort_order' => ($i + 1) * 10],
            );
        }
    }
}

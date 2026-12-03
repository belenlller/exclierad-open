<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Warehouse;
use Database\Seeders\Concerns\SkipsWhenClinicLive;
use Illuminate\Database\Seeder;

/** Almacenes por sucursal (General + CEYE). Idempotente, sin PHI. */
class WarehouseSeeder extends Seeder
{
    use SkipsWhenClinicLive;

    public function run(): void
    {
        if ($this->skipWhenClinicLive()) {
            return;
        }

        foreach (Branch::all() as $branch) {
            Warehouse::firstOrCreate(
                ['branch_id' => $branch->id, 'name' => 'Almacén General'],
                ['type' => 'general', 'active' => true],
            );
            Warehouse::firstOrCreate(
                ['branch_id' => $branch->id, 'name' => 'CEYE'],
                ['type' => 'ceye', 'active' => true],
            );
        }
    }
}

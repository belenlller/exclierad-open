<?php

namespace Database\Seeders;

use App\Models\Bed;
use App\Models\Branch;
use App\Models\CieCode;
use App\Models\CrashCart;
use Database\Seeders\Concerns\SkipsWhenClinicLive;
use Illuminate\Database\Seeder;

/** Camas, carro rojo y catálogo CIE inicial. Idempotente, sin PHI. */
class WardSeeder extends Seeder
{
    use SkipsWhenClinicLive;

    public function run(): void
    {
        if ($this->skipWhenClinicLive()) {
            return;
        }

        foreach (Branch::all() as $branch) {
            foreach (['REC-1' => 'recuperacion', 'REC-2' => 'recuperacion', 'OBS-1' => 'observacion'] as $name => $area) {
                Bed::firstOrCreate(
                    ['branch_id' => $branch->id, 'name' => $name],
                    ['area' => $area, 'status' => 'disponible', 'active' => true],
                );
            }
            CrashCart::firstOrCreate(
                ['branch_id' => $branch->id, 'location' => 'Recuperación'],
                ['status' => 'sellado', 'active' => true],
            );
        }

        // Catálogo CIE-11 inicial (códigos frecuentes en imagen/cirugía plástica/ambulatoria).
        // El catálogo completo se importa después (OMS); el modelo ya es buscable (Scout).
        $codes = [
            ['code' => 'LC30', 'title' => 'Ptosis palpebral'],
            ['code' => 'LC5B', 'title' => 'Blefarocalasia'],
            ['code' => 'AB31', 'title' => 'Desviación del tabique nasal'],
            ['code' => 'ME84', 'title' => 'Hipertrofia mamaria'],
            ['code' => 'LB7E', 'title' => 'Lipomatosis localizada'],
            ['code' => 'ME66', 'title' => 'Cicatriz hipertrófica'],
            ['code' => 'EE60', 'title' => 'Queloide'],
            ['code' => 'DB30', 'title' => 'Hernia umbilical'],
            ['code' => 'DB31', 'title' => 'Hernia inguinal'],
            ['code' => 'FB80', 'title' => 'Lumbalgia'],
            ['code' => 'FA20', 'title' => 'Gonartrosis'],
            ['code' => 'NA02', 'title' => 'Fractura de cráneo'],
            ['code' => 'NC32', 'title' => 'Fractura de radio distal'],
            ['code' => 'NC72', 'title' => 'Fractura de tobillo'],
            ['code' => 'CA40', 'title' => 'Neumonía'],
            ['code' => 'DC31', 'title' => 'Colelitiasis'],
            ['code' => 'GB60', 'title' => 'Litiasis renal'],
            ['code' => 'JA00', 'title' => 'Embarazo confirmado'],
            ['code' => '2C61', 'title' => 'Tumor benigno de mama'],
            ['code' => '8A80', 'title' => 'Cefalea'],
        ];
        foreach ($codes as $c) {
            CieCode::firstOrCreate(['code' => $c['code']], [...$c, 'edition' => 'CIE-11', 'active' => true]);
        }
    }
}

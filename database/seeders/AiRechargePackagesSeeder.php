<?php

namespace Database\Seeders;

use App\Models\AiRechargePackage;
use Illuminate\Database\Seeder;

/** Paquetes de recarga de créditos de IA (precios MXN). Idempotente. */
class AiRechargePackagesSeeder extends Seeder
{
    public function run(): void
    {
        $packages = [
            ['slug' => 'basico-500',  'name' => 'Básico', 'description' => '500 créditos para empezar',        'credits' => 500,  'price_mxn' => 500.00,  'discount_percent' => 0,  'sort_order' => 10],
            ['slug' => 'medio-1500',  'name' => 'Medio',  'description' => '1,500 créditos con 10% de descuento', 'credits' => 1500, 'price_mxn' => 1350.00, 'discount_percent' => 10, 'sort_order' => 20],
            ['slug' => 'pro-5000',    'name' => 'Pro',    'description' => '5,000 créditos con 15% de descuento', 'credits' => 5000, 'price_mxn' => 4250.00, 'discount_percent' => 15, 'sort_order' => 30],
        ];

        foreach ($packages as $p) {
            AiRechargePackage::updateOrCreate(['slug' => $p['slug']], array_merge($p, ['is_active' => true]));
        }
    }
}

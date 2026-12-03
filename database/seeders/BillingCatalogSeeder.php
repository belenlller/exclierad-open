<?php

namespace Database\Seeders;

use App\Models\Client;
use App\Models\Payer;
use Illuminate\Database\Seeder;

/**
 * Catálogo de facturación idempotente (corre en prod con SEED_CATALOGS=true).
 * Garantiza lo que la facturación de público en general necesita SIEMPRE:
 *  - El pagador "Público en General" (requisito permanente del dominio).
 *  - El cliente receptor genérico (RFC XAXX010101000) para la factura global.
 */
class BillingCatalogSeeder extends Seeder
{
    public function run(): void
    {
        Payer::firstOrCreate(['name' => 'Público en General']);

        Client::firstOrCreate(
            ['tax_id' => 'XAXX010101000', 'legal_name' => 'PUBLICO EN GENERAL'],
            ['tax_system' => '616', 'zip' => '', 'default_cfdi_use' => 'S01'],
        );

        // Caja (feat/caja): catálogo de las 8 formas de pago (renombrable/ocultable, sin borrado).
        $this->call(PaymentMethodSeeder::class);
    }
}

<?php

namespace Database\Seeders;

use App\Models\Emisor;
use Database\Seeders\Concerns\SkipsWhenClinicLive;
use Illuminate\Database\Seeder;

/**
 * Emisor de CFDI FICTICIO para la demostración, en MODO PRUEBA.
 *
 * Usa el RFC genérico de pruebas que publica el SAT para entornos de prueba (EKU9003173C9) y NO
 * trae organización de Facturapi ni referencia a llave: no puede timbrar hasta que el centro
 * configure su propio emisor (y, para probar, una llave `sk_test_` de Facturapi). Nombre visible
 * marcado "(PRUEBAS)". Idempotente (firstOrCreate por nombre); con la base en vivo no se siembra.
 */
class DemoEmisorSeeder extends Seeder
{
    use SkipsWhenClinicLive;

    public const NAME = 'Emisor de demostración (PRUEBAS)';

    public function run(): void
    {
        if ($this->skipWhenClinicLive()) {
            return;
        }

        Emisor::firstOrCreate(
            ['name' => self::NAME],
            [
                'rfc' => 'EKU9003173C9',              // RFC genérico de pruebas del SAT (no es real)
                'razon_social' => 'ESCUELA KEMPER URGATE', // razón social asociada a ese RFC de pruebas
                'regimen_fiscal' => '601',
                'pais' => 'MEX',
                'facturapi_organization_id' => null,   // sin organización: no timbra
                'secret_key_ref' => null,              // sin llave: nunca modo live
                'default_sat_product_key' => '85121800', // Servicios de diagnóstico por imagen
                'default_sat_unit_key' => 'E48',         // Unidad de servicio
                'default_cfdi_use' => 'G03',             // Gastos en general
                'series' => 'DEMO',
                'active' => true,
            ],
        );
    }
}

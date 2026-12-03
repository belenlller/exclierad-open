<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Los seeders de demostración corren en el ARRANQUE de producción (docker/entrypoint.sh), donde la
 * imagen se construye con `composer install --no-dev`. Si Faker vuelve a `require-dev`, `fake()` no
 * existe allá y DemoDataSeeder revienta en silencio (pasó el 21-oct-2026: el demo quedó sin historia).
 */
class DemoSeedersRunInProductionTest extends TestCase
{
    public function test_faker_es_dependencia_de_produccion(): void
    {
        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true);

        $this->assertArrayHasKey('fakerphp/faker', $composer['require'] ?? [], 'Faker debe estar en "require": los seeders demo usan fake() en producción.');
        $this->assertArrayNotHasKey('fakerphp/faker', $composer['require-dev'] ?? []);
    }

    public function test_si_otra_instancia_tiene_el_candado_no_se_siembra_la_historia(): void
    {
        $this->refreshDatabaseForThisTest();
        $this->seed(\Database\Seeders\DemoCatalogSeeder::class);
        $this->seed(\Database\Seeders\DemoUsersSeeder::class);

        $lock = \Illuminate\Support\Facades\Cache::lock('seed:demo_data', 60);
        $this->assertTrue($lock->get(), 'no se pudo tomar el candado de prueba');

        $this->seed(\Database\Seeders\DemoDataSeeder::class);
        $this->assertSame(0, \App\Models\Study::count(), 'Con el candado ajeno, DemoDataSeeder no debe sembrar.');

        $lock->release();
        $this->seed(\Database\Seeders\DemoDataSeeder::class);
        $this->assertGreaterThan(0, \App\Models\Study::count());
    }

    private function refreshDatabaseForThisTest(): void
    {
        $this->artisan('migrate', ['--force' => true]);
    }

    public function test_el_idioma_de_faker_existe(): void
    {
        $locale = (string) config('app.faker_locale');
        $this->assertDirectoryExists(base_path('vendor/fakerphp/faker/src/Faker/Provider/'.$locale), "Faker no trae el idioma {$locale}: caería a en_US.");
    }
}

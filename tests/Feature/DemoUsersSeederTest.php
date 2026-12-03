<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\User;
use Database\Seeders\DemoUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * DemoUsersSeeder corre en CADA arranque en frío de Cloud Run (SEED_CATALOGS=true).
 *
 * M-011 / H-009: con firstOrCreate, Hash::make se evaluaba aunque los 9 usuarios ya
 * existieran → 9 bcrypt por arranque, 84 s medidos en Cloud Run. Estas pruebas
 * blindan que el seeder sigue siendo idempotente, que solo hashea al CREAR y que no pisa
 * el password de un usuario que ya existe.
 */
class DemoUsersSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_segunda_corrida_no_cambia_el_hash_del_password(): void
    {
        Branch::create(['name' => 'Sucursal Centro']);

        $this->seed(DemoUsersSeeder::class);
        $primero = User::where('email', 'recepcion@exclierad.test')->value('password');

        $this->seed(DemoUsersSeeder::class);
        $segundo = User::where('email', 'recepcion@exclierad.test')->value('password');

        $this->assertNotNull($primero);
        $this->assertSame($primero, $segundo, 'El seeder re-hasheó el password de un usuario existente');
        $this->assertTrue(Hash::check('password', $segundo));
        $this->assertSame(9, User::count(), 'La segunda corrida duplicó usuarios');
        $this->assertSame(9, User::where('is_demo', true)->count(), 'Toda cuenta sembrada debe quedar marcada is_demo');
    }

    public function test_no_llama_bcrypt_si_los_usuarios_ya_existen(): void
    {
        Branch::create(['name' => 'Sucursal Centro']);
        $this->seed(DemoUsersSeeder::class);

        Hash::shouldReceive('make')->never();
        $this->seed(DemoUsersSeeder::class);
    }

    public function test_no_pisa_el_password_de_un_usuario_existente(): void
    {
        Branch::create(['name' => 'Sucursal Centro']);
        $this->seed(DemoUsersSeeder::class);

        $admin = User::where('email', 'admin@exclierad.test')->first();
        $admin->password = 'otra-clave-cambiada';
        $admin->save();

        $this->seed(DemoUsersSeeder::class);

        $this->assertTrue(Hash::check('otra-clave-cambiada', $admin->fresh()->password));
    }
}

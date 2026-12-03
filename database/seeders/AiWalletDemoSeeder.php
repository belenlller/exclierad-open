<?php

namespace Database\Seeders;

use App\Models\AiWallet;
use Database\Seeders\Concerns\SkipsWhenClinicLive;
use Illuminate\Database\Seeder;

/**
 * DEMO: mantiene el monedero global de IA con saldo holgado para que las pruebas
 * (dictado, residente, MedGemma) no se bloqueen con 402 "saldo insuficiente".
 *
 * Idempotente: si el saldo está por debajo del objetivo, lo recarga al objetivo
 * (no acumula en cada deploy). Cuando entre facturación real de IA, eliminar este
 * seeder del entrypoint.
 */
class AiWalletDemoSeeder extends Seeder
{
    use SkipsWhenClinicLive;

    private const TARGET_BALANCE = 1000000; // créditos demo (muy holgado)

    public function run(): void
    {
        if ($this->skipWhenClinicLive()) {
            return;
        }

        $wallet = AiWallet::firstOrCreate(
            ['branch_id' => null],
            ['balance' => 0, 'grace_limit' => 0],
        );

        if ((float) $wallet->balance < self::TARGET_BALANCE) {
            $wallet->balance = self::TARGET_BALANCE;
            $wallet->save();
        }
    }
}

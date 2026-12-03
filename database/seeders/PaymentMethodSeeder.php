<?php

namespace Database\Seeders;

use App\Enums\PaymentMethod;
use App\Models\PaymentMethodSetting;
use Illuminate\Database\Seeder;

/**
 * Catálogo de formas de pago (neutral: corre también con la base en vivo).
 *
 * Idempotente POR LÍNEA: `firstOrCreate` por clave. Nunca pisa un nombre renombrado ni vuelve
 * visible una forma oculta: solo da de alta la fila que falte, con el nombre por defecto.
 */
class PaymentMethodSeeder extends Seeder
{
    public function run(): void
    {
        foreach (PaymentMethod::cases() as $i => $method) {
            PaymentMethodSetting::firstOrCreate(
                ['method' => $method->value],
                ['label' => $method->label(), 'active' => true, 'sort_order' => ($i + 1) * 10],
            );
        }
    }
}

<?php

namespace Database\Seeders;

use App\Models\FeeRule;
use App\Models\Payer;
use App\Models\StudyType;
use Database\Seeders\Concerns\SkipsWhenClinicLive;
use Illuminate\Database\Seeder;

/**
 * Reglas de HONORARIOS de ejemplo (genéricas, ficticias) para la demostración.
 *
 * Los honorarios son DATOS (`fee_rules`), no código: StudyCostService busca la regla más
 * específica (estudio + convenio → estudio → convenio → global). Este seeder deja una regla
 * por cada nivel para que el demo muestre el lookup completo:
 *
 *   global          médico 20 % · técnico 8 % (sobre el precio S/IVA)
 *   por convenio    "IMSS subrogación": médico 15 %
 *   por estudio     RM de cerebro simple: médico 25 %
 *   estudio+conv.   Mastografía de tamizaje con "Empresa Demo": técnico $80 fijos
 *
 * Idempotente por clave natural (study_type_id, payer_id, applies_to), con NULL tratado como
 * NULL (no `= NULL`). No pisa reglas que el centro haya editado: solo crea las que faltan.
 */
class FeeRulesSeeder extends Seeder
{
    use SkipsWhenClinicLive;

    public function run(): void
    {
        if ($this->skipWhenClinicLive()) {
            return;
        }

        $imss = Payer::where('name', 'IMSS subrogación')->value('id');
        $empresa = Payer::where('name', 'Empresa Demo')->value('id');
        $rmCerebro = StudyType::where('name', 'Resonancia magnética de cerebro simple')->value('id');
        $mastoTamizaje = StudyType::where('name', 'Mastografía bilateral de tamizaje')->value('id');

        $rules = [
            ['name' => 'Médico: 20 % s/IVA (regla general)', 'study_type_id' => null, 'payer_id' => null,
                'calculation_type' => 'percentage', 'value' => 20.00, 'applies_to' => 'doctor'],
            ['name' => 'Técnico: 8 % s/IVA (regla general)', 'study_type_id' => null, 'payer_id' => null,
                'calculation_type' => 'percentage', 'value' => 8.00, 'applies_to' => 'technician'],
            ['name' => 'Médico: 15 % s/IVA (convenio IMSS subrogación)', 'study_type_id' => null, 'payer_id' => $imss,
                'calculation_type' => 'percentage', 'value' => 15.00, 'applies_to' => 'doctor', 'needs' => $imss],
            ['name' => 'Médico: 25 % s/IVA (RM de cerebro)', 'study_type_id' => $rmCerebro, 'payer_id' => null,
                'calculation_type' => 'percentage', 'value' => 25.00, 'applies_to' => 'doctor', 'needs' => $rmCerebro],
            ['name' => 'Técnico: $80 fijos (mastografía de tamizaje, Empresa Demo)', 'study_type_id' => $mastoTamizaje, 'payer_id' => $empresa,
                'calculation_type' => 'fixed', 'value' => 80.00, 'applies_to' => 'technician', 'needs' => $mastoTamizaje && $empresa],
        ];

        foreach ($rules as $rule) {
            // Si falta el catálogo que la regla necesita, no se fuerza nada.
            if (array_key_exists('needs', $rule) && ! $rule['needs']) {
                continue;
            }
            unset($rule['needs']);

            $exists = FeeRule::query()
                ->when($rule['study_type_id'], fn ($q, $id) => $q->where('study_type_id', $id), fn ($q) => $q->whereNull('study_type_id'))
                ->when($rule['payer_id'], fn ($q, $id) => $q->where('payer_id', $id), fn ($q) => $q->whereNull('payer_id'))
                ->where('applies_to', $rule['applies_to'])
                ->exists();

            if (! $exists) {
                FeeRule::create($rule + ['requires_material' => false, 'active' => true]);
            }
        }
    }
}

<?php

namespace App\Services;

use App\Models\FeeRule;
use App\Models\PriceList;
use App\Models\Study;
use App\Models\StudyCost;

/**
 * Costos por estudio (precio por dependencia + honorarios por reglas de datos), SIEMPRE
 * server-side. Fuente única usada por recepción (WorklistController) y por
 * la programación quirúrgica (AgendaQxController) para que una cirugía se cobre como estudio.
 */
class StudyCostService
{
    public function build(Study $study, array $studyTypeIds, int $payerId): void
    {
        foreach ($studyTypeIds as $studyTypeId) {
            $priceEntry = PriceList::where('study_type_id', $studyTypeId)
                ->where('payer_id', $payerId)
                ->first();

            $price = $priceEntry ? (float) $priceEntry->price : 0.0;

            // Honorarios como datos (fee_rules), por especificidad:
            // study_type+payer → study_type → payer → global.
            $feeRule = FeeRule::where('active', true)
                ->where(function ($query) use ($studyTypeId, $payerId) {
                    $query->where(function ($q) use ($studyTypeId, $payerId) {
                        $q->where('study_type_id', $studyTypeId)->where('payer_id', $payerId);
                    })->orWhere(function ($q) use ($studyTypeId) {
                        $q->where('study_type_id', $studyTypeId)->whereNull('payer_id');
                    })->orWhere(function ($q) use ($payerId) {
                        $q->whereNull('study_type_id')->where('payer_id', $payerId);
                    })->orWhere(function ($q) {
                        $q->whereNull('study_type_id')->whereNull('payer_id');
                    });
                })
                ->orderByRaw('study_type_id DESC, payer_id DESC')
                ->first();

            $doctorFee = 0.0;
            $technicianFee = 0.0;
            $materialCost = 0.0;

            if ($feeRule) {
                $feeVal = (float) $feeRule->value;
                $calculatedFee = $feeRule->calculation_type === 'percentage'
                    ? ($price * $feeVal / 100.0)
                    : $feeVal;

                if ($feeRule->applies_to === 'doctor') {
                    $doctorFee = $calculatedFee;
                } elseif ($feeRule->applies_to === 'technician') {
                    $technicianFee = $calculatedFee;
                }

                if ($feeRule->requires_material) {
                    $materialCost = 50.0;
                }
            }

            StudyCost::create([
                'study_id' => $study->id,
                'study_type_id' => $studyTypeId,
                'price' => $price,
                'doctor_fee' => $doctorFee,
                'technician_fee' => $technicianFee,
                'material_cost' => $materialCost,
            ]);
        }
    }
}

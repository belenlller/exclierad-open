<?php

namespace App\Console\Commands;

use App\Models\StudyCost;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Rellena study_costs faltantes desde price_list (precio por study_type+payer)
 * y fee_rules (honorarios por especificidad), replicando la lógica de
 * WorklistController::buildStudyCosts. Repara estudios que quedaron sin fila
 * de costo (por ejemplo, cargados por otra vía) y por los que el POS calculaba $0.00.
 *
 * Idempotente: solo crea filas (study_id, study_type_id) que no existen.
 * Por defecto crea SOLO cuando hay precio > 0 (lo que desbloquea el cobro);
 * los pares sin precio en price_list se reportan para precio manual.
 */
class BackfillStudyCosts extends Command
{
    protected $signature = 'studies:backfill-costs
        {--dry-run : No escribe; solo reporta qué haría}
        {--include-zero : También crea filas con precio 0 (no recomendado)}';

    protected $description = 'Rellena study_costs faltantes desde price_list y fee_rules (repara cobros en $0.00)';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $includeZero = (bool) $this->option('include-zero');

        // 1. Mapa de precios: "{study_type_id}:{payer_id}" => price
        $this->info('Cargando price_list...');
        $priceMap = [];
        DB::table('price_list')->select('study_type_id', 'payer_id', 'price')->orderBy('id')->each(function ($r) use (&$priceMap) {
            $priceMap["{$r->study_type_id}:{$r->payer_id}"] = (float) $r->price;
        });
        $this->line('  precios cargados: ' . count($priceMap));

        // 2. Reglas de honorarios activas (para lookup por especificidad)
        $feeRules = DB::table('fee_rules')->where('active', true)->get();

        // 3. Pares (study, study_type) SIN fila de study_costs, con el payer del estudio
        $missingQuery = DB::table('study_study_type as sst')
            ->join('studies as s', 's.id', '=', 'sst.study_id')
            ->leftJoin('study_costs as sc', function ($j) {
                $j->on('sc.study_id', '=', 'sst.study_id')
                  ->on('sc.study_type_id', '=', 'sst.study_type_id');
            })
            ->whereNull('sc.id')
            ->select('sst.study_id', 'sst.study_type_id', 's.payer_id')
            ->orderBy('sst.study_id');

        $created = 0;
        $skippedNoPrice = 0;
        $rows = [];
        $studiesTouched = [];
        $studiesNoPrice = [];

        $missingQuery->chunk(2000, function ($chunk) use (&$created, &$skippedNoPrice, &$rows, &$studiesTouched, &$studiesNoPrice, $priceMap, $feeRules, $dry, $includeZero) {
            foreach ($chunk as $m) {
                $key = "{$m->study_type_id}:{$m->payer_id}";
                $price = $priceMap[$key] ?? 0.0;

                if ($price <= 0 && ! $includeZero) {
                    $skippedNoPrice++;
                    $studiesNoPrice[$m->study_id] = true;
                    continue;
                }

                [$doctorFee, $technicianFee, $materialCost] = $this->resolveFees($feeRules, (int) $m->study_type_id, (int) $m->payer_id, $price);

                if (! $dry) {
                    $rows[] = [
                        'study_id' => $m->study_id,
                        'study_type_id' => $m->study_type_id,
                        'price' => $price,
                        'doctor_fee' => $doctorFee,
                        'technician_fee' => $technicianFee,
                        'material_cost' => $materialCost,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                    if (count($rows) >= 500) {
                        StudyCost::insert($rows);
                        $rows = [];
                    }
                }
                $created++;
                $studiesTouched[$m->study_id] = true;
            }
        });

        if (! $dry && ! empty($rows)) {
            StudyCost::insert($rows);
        }

        $this->newLine();
        $this->info($dry ? '— DRY RUN (no se escribió nada) —' : '— BACKFILL APLICADO —');
        $this->table(['Métrica', 'Valor'], [
            ['Filas study_costs ' . ($dry ? 'a crear' : 'creadas'), number_format($created)],
            ['Estudios afectados (con precio)', number_format(count($studiesTouched))],
            ['Pares sin precio en price_list (omitidos)', number_format($skippedNoPrice)],
            ['Estudios que quedan sin costo (precio manual)', number_format(count(array_diff_key($studiesNoPrice, $studiesTouched)))],
        ]);

        return self::SUCCESS;
    }

    /**
     * Honorarios por especificidad: (type+payer) → (type) → (payer) → global.
     * Réplica de WorklistController::buildStudyCosts.
     */
    private function resolveFees($feeRules, int $studyTypeId, int $payerId, float $price): array
    {
        $match = null;
        $bestScore = -1;
        foreach ($feeRules as $fr) {
            $score = -1;
            if ((int) $fr->study_type_id === $studyTypeId && (int) $fr->payer_id === $payerId) {
                $score = 3;
            } elseif ((int) $fr->study_type_id === $studyTypeId && $fr->payer_id === null) {
                $score = 2;
            } elseif ($fr->study_type_id === null && (int) $fr->payer_id === $payerId) {
                $score = 1;
            } elseif ($fr->study_type_id === null && $fr->payer_id === null) {
                $score = 0;
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $match = $fr;
            }
        }

        $doctorFee = 0.0;
        $technicianFee = 0.0;
        $materialCost = 0.0;

        if ($match) {
            $feeVal = (float) $match->value;
            $calculatedFee = $match->calculation_type === 'percentage'
                ? ($price * $feeVal / 100.0)
                : $feeVal;

            if ($match->applies_to === 'doctor') {
                $doctorFee = $calculatedFee;
            } elseif ($match->applies_to === 'technician') {
                $technicianFee = $calculatedFee;
            }

            if ($match->requires_material) {
                $materialCost = 50.0;
            }
        }

        return [$doctorFee, $technicianFee, $materialCost];
    }
}

<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\FeeRule;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\PriceList;
use App\Models\Study;
use App\Models\StudyCost;
use App\Models\StudyType;
use App\Services\StudyCostService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Honorarios modelados como DATOS (fee_rules), no en código, con lookup por
 * especificidad: (study_type+payer) → (study_type) → (payer) → global
 * La fuente de verdad es App\Services\StudyCostService::build,
 * usada por recepción (WorklistController) y por la programación quirúrgica
 * (AgendaQxController). Este corte de M-002
 * blinda que la regla MÁS específica gane y que el fallback baje en el orden correcto.
 */
class FeeRuleSpecificityTest extends TestCase
{
    use RefreshDatabase;

    private StudyType $studyType;
    private Payer $payer;
    private Study $study;

    protected function setUp(): void
    {
        parent::setUp();

        $modality = Modality::create(['name' => 'Radiografía', 'code' => 'CR']);
        $this->studyType = StudyType::create([
            'modality_id' => $modality->id,
            'name' => 'Tórax PA',
        ]);
        $branch = Branch::create(['name' => 'Matriz']);
        $this->payer = Payer::create(['name' => 'Particular']);
        $patient = Patient::create([
            'first_name' => 'Juan',
            'paternal_last_name' => 'Pérez',
            'birth_date' => '1980-01-01',
            'municipality' => 'CHIHUAHUA',
            'phone_primary' => '6141234567',
        ]);

        $this->study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => $this->payer->id,
            'study_date' => now(),
        ]);
    }

    /** Crea una regla de honorario fija (en pesos) para un doctor. */
    private function feeRule(?int $studyTypeId, ?int $payerId, float $value, bool $active = true): void
    {
        FeeRule::create([
            'name' => "regla-{$value}",
            'study_type_id' => $studyTypeId,
            'payer_id' => $payerId,
            'calculation_type' => 'fixed',
            'value' => $value,
            'applies_to' => 'doctor',
            'requires_material' => false,
            'active' => $active,
        ]);
    }

    private function build(): StudyCost
    {
        app(StudyCostService::class)->build(
            $this->study,
            [$this->studyType->id],
            $this->payer->id,
        );

        return StudyCost::where('study_id', $this->study->id)->firstOrFail();
    }

    public function test_la_regla_study_type_mas_payer_gana_sobre_las_menos_especificas(): void
    {
        // Las cuatro tiras de especificidad presentes a la vez: debe ganar la más específica.
        $this->feeRule($this->studyType->id, $this->payer->id, 300); // type+payer
        $this->feeRule($this->studyType->id, null, 200);             // type
        $this->feeRule(null, $this->payer->id, 100);                 // payer
        $this->feeRule(null, null, 50);                              // global

        $this->assertEqualsWithDelta(300.00, (float) $this->build()->doctor_fee, 0.001);
    }

    public function test_cae_a_regla_por_study_type_cuando_no_hay_type_mas_payer(): void
    {
        $this->feeRule($this->studyType->id, null, 200); // type (gana)
        $this->feeRule(null, $this->payer->id, 100);     // payer
        $this->feeRule(null, null, 50);                  // global

        $this->assertEqualsWithDelta(200.00, (float) $this->build()->doctor_fee, 0.001);
    }

    public function test_cae_a_regla_por_payer_cuando_no_hay_reglas_por_study_type(): void
    {
        $this->feeRule(null, $this->payer->id, 100); // payer (gana)
        $this->feeRule(null, null, 50);              // global

        $this->assertEqualsWithDelta(100.00, (float) $this->build()->doctor_fee, 0.001);
    }

    public function test_cae_a_la_regla_global_cuando_no_hay_nada_mas_especifico(): void
    {
        $this->feeRule(null, null, 50); // global (único)

        $this->assertEqualsWithDelta(50.00, (float) $this->build()->doctor_fee, 0.001);
    }

    public function test_una_regla_inactiva_se_ignora_y_gana_la_activa_menos_especifica(): void
    {
        // La más específica está inactiva: el scope active() la excluye y gana la de type.
        $this->feeRule($this->studyType->id, $this->payer->id, 300, active: false);
        $this->feeRule($this->studyType->id, null, 200, active: true);

        $this->assertEqualsWithDelta(200.00, (float) $this->build()->doctor_fee, 0.001);
    }

    public function test_honorario_porcentual_se_calcula_server_side_sobre_el_precio_del_price_list(): void
    {
        // Precio s/IVA del price_list para (type, payer).
        PriceList::create([
            'study_type_id' => $this->studyType->id,
            'payer_id' => $this->payer->id,
            'price' => 1000.0,
        ]);
        // Regla porcentual 10 % para el doctor → 100.00, derivado del precio, no del cliente.
        FeeRule::create([
            'name' => 'porcentaje-doctor',
            'study_type_id' => $this->studyType->id,
            'payer_id' => $this->payer->id,
            'calculation_type' => 'percentage',
            'value' => 10.0,
            'applies_to' => 'doctor',
            'requires_material' => false,
            'active' => true,
        ]);

        $cost = $this->build();
        $this->assertEqualsWithDelta(1000.00, (float) $cost->price, 0.001);       // precio del catálogo
        $this->assertEqualsWithDelta(100.00, (float) $cost->doctor_fee, 0.001);   // 10 % de 1000
    }
}

<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\DiscountReason;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\PaymentCategory;
use App\Models\Study;
use App\Models\StudyCost;
use App\Models\StudyType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Verdades del dominio del COBRO blindadas con tests de regresión.
 *
 * Cubre el primer corte de M-002 (metas de auditoría del proyecto):
 *  - Verdad del cobro = payments (Study::isPaid deriva de la relación, nunca de flags).
 *  - IVA 16 % y total recalculados SIEMPRE server-side (PaymentController::store),
 *    ignorando cualquier monto que mande el cliente.
 *  - Descuento (pesos y %) prorrateado en payment_categories: Sum(amount) = subtotal-descuento
 *    y Sum(amount) * 1.16 = total.
 *  - No se permite doble cobro sobre un estudio ya pagado.
 *  - Autorización por rol: sin el gate `cobrar` el cobro se rechaza (403).
 */
class PaymentBillingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Arma el grafo mínimo del dominio (catálogos + paciente + estudio con costos)
     * y devuelve el estudio recién creado con el precio s/IVA indicado.
     */
    private function makeStudyWithCost(float $price = 1000.0): Study
    {
        $modality = Modality::create(['name' => 'Radiografía', 'code' => 'CR']);
        $studyType = StudyType::create([
            'modality_id' => $modality->id,
            'name' => 'Tórax PA',
        ]);
        $branch = Branch::create(['name' => 'Matriz']);
        $payer = Payer::create(['name' => 'Particular']);
        $patient = Patient::create([
            'first_name' => 'Juan',
            'paternal_last_name' => 'Pérez',
            'birth_date' => '1980-01-01',
            'municipality' => 'CHIHUAHUA',
            'phone_primary' => '6141234567',
        ]);

        $study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => $payer->id,
            'study_date' => now(),
        ]);

        StudyCost::create([
            'study_id' => $study->id,
            'study_type_id' => $studyType->id,
            'price' => $price,
        ]);

        return $study;
    }

    /** Usuario cobrador (RECEPCION) con sucursal asignada. */
    private function makeCashier(): User
    {
        $branch = Branch::firstOrCreate(['name' => 'Matriz']);

        return User::create([
            'name' => 'Recepción',
            'email' => 'recepcion@test.local',
            'password' => bcrypt('secret'),
            'role' => UserRole::RECEPCION->value,
            'branch_id' => $branch->id,
        ]);
    }

    public function test_iva_16_y_total_se_recalculan_server_side_ignorando_al_cliente(): void
    {
        $study = $this->makeStudyWithCost(1000.0);
        $cashier = $this->makeCashier();

        $this->actingAs($cashier)->post(route('payments.store'), [
            'study_ids' => [$study->id],
            'payment_method' => 'efectivo',
            'discount_type' => 'pesos',
            'discount_amount' => 0,
            // Montos maliciosos del cliente: deben ser IGNORADOS server-side.
            'subtotal' => 1,
            'tax' => 0,
            'total' => 1,
        ]);

        $this->assertDatabaseCount('payments', 1);
        $payment = Payment::first();

        $this->assertEqualsWithDelta(1000.00, (float) $payment->subtotal, 0.001);
        $this->assertEqualsWithDelta(160.00, (float) $payment->tax, 0.001);   // 1000 * 0.16
        $this->assertEqualsWithDelta(1160.00, (float) $payment->total, 0.001); // 1000 * 1.16
    }

    /**
     * BM-02: 3,198.28 s/IVA × 1.16 = 3,710.0048 → total $3,710.00. El importe exacto se cobra sin centavo de
     * más y sin cambio; un centavo menos se rechaza. Las comparaciones van en centavos enteros.
     */
    public function test_bm02_el_importe_exacto_del_total_redondeado_se_cobra(): void
    {
        $study = $this->makeStudyWithCost(3198.28);
        $cashier = $this->makeCashier();

        $this->actingAs($cashier)->post(route('payments.store'), [
            'study_ids' => [$study->id],
            'discount_type' => 'pesos',
            'discount_amount' => 0,
            'tenders' => [['method' => 'efectivo', 'amount' => '3709.99']],
        ]);
        $this->assertDatabaseCount('payments', 0);

        $this->actingAs($cashier)->post(route('payments.store'), [
            'study_ids' => [$study->id],
            'discount_type' => 'pesos',
            'discount_amount' => 0,
            'tenders' => [['method' => 'efectivo', 'amount' => '3710.00']],
        ]);
        $this->assertDatabaseCount('payments', 1);
        $payment = Payment::first();
        $this->assertEqualsWithDelta(3710.00, (float) $payment->total, 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $payment->change_given, 0.001);
    }

    /** BM-02: el POS compara en centavos con resources/js/lib/money.js (guardia de archivo; sin corredor JS). */
    public function test_bm02_el_pos_compara_en_centavos(): void
    {
        $vue = (string) file_get_contents(resource_path('js/Pages/Worklist.vue'));
        $this->assertStringContainsString("from '@/lib/money'", $vue);
        $this->assertMatchesRegularExpression('/checkoutShort = computed\(\(\) => fromCents\(Math\.max\(0, checkoutTotalCents\.value - tendersCents\.value\)\)\)/', $vue);
        $this->assertStringNotContainsString('checkoutCalculatedMath.value.total - tendersSum.value', $vue);
    }

    public function test_descuento_en_pesos_se_prorratea_y_el_total_deriva_del_neto(): void
    {
        $study = $this->makeStudyWithCost(1000.0);
        $cashier = $this->makeCashier();

        $this->actingAs($cashier)->post(route('payments.store'), [
            'study_ids' => [$study->id],
            'payment_method' => 'efectivo',
            'discount_type' => 'pesos',
            'discount_amount' => 100,
            // El controller exige el motivo (catálogo discount_reasons) cuando hay descuento.
            'discount_reason_id' => DiscountReason::create(['name' => 'Cortesía'])->id,
        ]);

        $payment = Payment::first();
        // Neto = 1000 - 100 = 900 → tax 144, total 1044.
        $this->assertEqualsWithDelta(1000.00, (float) $payment->subtotal, 0.001);
        $this->assertEqualsWithDelta(100.00, (float) $payment->discount_amount, 0.001);
        $this->assertEqualsWithDelta(144.00, (float) $payment->tax, 0.001);
        $this->assertEqualsWithDelta(1044.00, (float) $payment->total, 0.001);

        // Invariante: Sum(payment_categories.amount) = neto y * 1.16 = total.
        $sumCategories = (float) PaymentCategory::where('payment_id', $payment->id)->sum('amount');
        $this->assertEqualsWithDelta(900.00, $sumCategories, 0.01);
        $this->assertEqualsWithDelta((float) $payment->total, $sumCategories * 1.16, 0.01);
    }

    public function test_descuento_en_porcentaje_se_convierte_a_pesos_server_side(): void
    {
        $study = $this->makeStudyWithCost(1000.0);
        $cashier = $this->makeCashier();

        $this->actingAs($cashier)->post(route('payments.store'), [
            'study_ids' => [$study->id],
            'payment_method' => 'efectivo',
            'discount_type' => 'percentage',
            'discount_amount' => 10, // 10 % de 1000 = 100
            'discount_reason_id' => DiscountReason::create(['name' => 'Cortesía'])->id,
        ]);

        $payment = Payment::first();
        $this->assertEqualsWithDelta(100.00, (float) $payment->discount_amount, 0.001);
        $this->assertEqualsWithDelta(1044.00, (float) $payment->total, 0.001);
    }

    public function test_isPaid_deriva_de_payments_no_de_flags_cacheados(): void
    {
        $study = $this->makeStudyWithCost(1000.0);
        $cashier = $this->makeCashier();

        // Antes de cobrar: no pagado (derivado de la relación, sin flag).
        $this->assertFalse($study->fresh()->isPaid());

        $this->actingAs($cashier)->post(route('payments.store'), [
            'study_ids' => [$study->id],
            'payment_method' => 'efectivo',
            'discount_type' => 'pesos',
            'discount_amount' => 0,
        ]);

        // Después: pagado, porque existe la relación payment_study.
        $this->assertTrue($study->fresh()->isPaid());
    }

    public function test_no_permite_doble_cobro_sobre_un_estudio_ya_pagado(): void
    {
        $study = $this->makeStudyWithCost(1000.0);
        $cashier = $this->makeCashier();

        $payload = [
            'study_ids' => [$study->id],
            'payment_method' => 'efectivo',
            'discount_type' => 'pesos',
            'discount_amount' => 0,
        ];

        $this->actingAs($cashier)->post(route('payments.store'), $payload);
        $this->assertDatabaseCount('payments', 1);

        // Segundo intento: rechazado con error, sin crear un segundo pago.
        $second = $this->actingAs($cashier)->post(route('payments.store'), $payload);
        $second->assertSessionHasErrors('error');
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_usuario_sin_permiso_cobrar_no_puede_cobrar(): void
    {
        $study = $this->makeStudyWithCost(1000.0);
        $branch = Branch::firstOrCreate(['name' => 'Matriz']);

        // MÉDICO: NO está en el gate `cobrar` (el técnico y recepción sí, por ser de mostrador).
        $medico = User::create([
            'name' => 'Médico',
            'email' => 'medico.nocobra@test.local',
            'password' => bcrypt('secret'),
            'role' => UserRole::MEDICO->value,
            'branch_id' => $branch->id,
        ]);

        $response = $this->actingAs($medico)->post(route('payments.store'), [
            'study_ids' => [$study->id],
            'payment_method' => 'efectivo',
            'discount_type' => 'pesos',
            'discount_amount' => 0,
        ]);

        // El middleware can:cobrar rechaza el cobro (403 o redirect según el handler web);
        // la invariante dura es que NO se creó ningún pago.
        $this->assertTrue($response->isForbidden() || $response->isRedirect(), 'el cobro debe rechazarse');
        $this->assertDatabaseCount('payments', 0);
    }
}

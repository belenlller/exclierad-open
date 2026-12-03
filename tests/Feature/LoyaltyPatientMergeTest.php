<?php

namespace Tests\Feature;

use App\Domain\Loyalty\LoyaltyMergeParticipant;
use App\Domain\Loyalty\Services\LoyaltyService;
use App\Domain\Patients\Services\PatientMergeService;
use App\Enums\UserRole;
use App\Models\LoyaltyCard;
use App\Models\LoyaltyPointMovement;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CajaFixtures;
use Tests\TestCase;

/**
 * La tarjeta de cliente frecuente al UNIFICAR expedientes duplicados (LoyaltyMergeParticipant):
 * los saldos se suman con ajustes con signo, revertir los regresa, nada se borra y ningún saldo
 * queda negativo.
 */
class LoyaltyPatientMergeTest extends TestCase
{
    use CajaFixtures;
    use RefreshDatabase;

    private User $admin;

    private LoyaltyService $loyalty;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCaja();
        $this->admin = $this->makeUser(UserRole::ADMIN);
        $this->actingAs($this->admin);
        $this->loyalty = app(LoyaltyService::class);
    }

    private function balance(Patient $p): float
    {
        return round((float) LoyaltyPointMovement::whereHas('card', fn ($q) => $q->where('patient_id', $p->id))->sum('points'), 2);
    }

    private function noNegativeBalances(): void
    {
        foreach (LoyaltyCard::all() as $card) {
            $this->assertGreaterThanOrEqual(0, $card->balance(), "Tarjeta #{$card->id} en negativo");
        }
    }

    public function test_el_participante_esta_registrado(): void
    {
        $this->assertContains(LoyaltyMergeParticipant::class, config('patient_merge.participants'));
    }

    public function test_si_ambos_tienen_tarjeta_el_final_conserva_la_suya_suma_saldos_y_revertir_los_regresa(): void
    {
        $alias = $this->makePatient('Alias');
        $final = $this->makePatient('Final');
        $this->loyalty->adjust($alias, 120, 'Saldo de prueba');
        $this->loyalty->adjust($final, 80, 'Saldo de prueba');
        $aliasCard = $this->loyalty->cardFor($alias);
        $finalCard = $this->loyalty->cardFor($final);
        $service = app(PatientMergeService::class);

        $preview = $service->preview($alias, $final);
        $this->assertContains('loyalty_cards', array_column($preview['moves'], 'table'));

        $merge = $service->merge($alias, $final, $this->admin, 'Duplicado de prueba.');

        // La pestaña "Unificaciones" muestra la tarjeta en el resumen guardado.
        $this->assertArrayHasKey('loyalty_cards', $merge->summary);
        $this->assertStringContainsString('120.00 pts', $merge->summary['loyalty_cards']['label']);
        $this->assertEqualsWithDelta(200.00, $this->balance($final), 0.001);
        $this->assertEqualsWithDelta(0.00, $this->balance($alias), 0.001);
        $this->assertFalse($aliasCard->fresh()->active);
        $this->assertSame($final->id, (int) $finalCard->fresh()->patient_id); // conserva la suya
        $this->assertSame(2, LoyaltyPointMovement::where('origin', 'unificacion')->count());
        $this->noNegativeBalances();

        $service->revert($merge, $this->admin, 'Eran dos personas distintas.');

        $this->assertEqualsWithDelta(80.00, $this->balance($final), 0.001);
        $this->assertEqualsWithDelta(120.00, $this->balance($alias), 0.001);
        $this->assertTrue($aliasCard->fresh()->active);
        $this->assertSame(4, LoyaltyPointMovement::where('origin', 'unificacion')->count()); // compensa, no borra
        $this->assertSame(6, LoyaltyPointMovement::count());
        $this->noNegativeBalances();
    }

    public function test_si_solo_el_alias_tiene_tarjeta_el_final_la_recibe_y_al_revertir_regresa(): void
    {
        $alias = $this->makePatient('Alias');
        $final = $this->makePatient('Final');
        $this->loyalty->adjust($alias, 150, 'Saldo de prueba');
        $card = $this->loyalty->cardFor($alias);
        $service = app(PatientMergeService::class);

        $merge = $service->merge($alias, $final, $this->admin, 'Duplicado de prueba.');

        $this->assertSame($final->id, (int) $card->fresh()->patient_id); // reasignada, mismo id
        $this->assertEqualsWithDelta(150.00, $this->balance($final), 0.001);
        $this->assertSame(1, $merge->items()->where('table_name', 'loyalty_cards')->count());

        // El expediente final gana puntos con esa tarjeta mientras está unificado.
        $this->loyalty->accrue($card->fresh(), 20, 'Cobro posterior');

        $service->revert($merge, $this->admin, 'Eran dos personas distintas.');

        $this->assertSame($alias->id, (int) $card->fresh()->patient_id);
        $this->assertEqualsWithDelta(150.00, $this->balance($alias), 0.001); // vuelve con lo suyo
        $this->assertEqualsWithDelta(20.00, $this->balance($final), 0.001);  // lo ganado después se queda
        $this->noNegativeBalances();
    }

    public function test_al_revertir_no_se_regresa_lo_que_el_final_ya_canjeo_y_nada_queda_negativo(): void
    {
        $alias = $this->makePatient('Alias');
        $final = $this->makePatient('Final');
        $this->loyalty->adjust($alias, 100, 'Saldo de prueba');
        $this->loyalty->adjust($final, 10, 'Saldo de prueba');
        $service = app(PatientMergeService::class);

        $merge = $service->merge($alias, $final, $this->admin, 'Duplicado de prueba.');
        $this->assertEqualsWithDelta(110.00, $this->balance($final), 0.001);

        // El final canjea 90 de los 110 mientras están unificados.
        $this->loyalty->redeem($this->loyalty->cardFor($final), 90, 'Canje en cobro');

        $service->revert($merge, $this->admin, 'Eran dos personas distintas.');

        // Regresa lo que quedaba (20); el final queda en 0, nunca en negativo.
        $this->assertEqualsWithDelta(20.00, $this->balance($alias), 0.001);
        $this->assertEqualsWithDelta(0.00, $this->balance($final), 0.001);
        $this->noNegativeBalances();
    }

    public function test_sin_tarjeta_en_el_alias_no_hay_nada_que_mover(): void
    {
        $alias = $this->makePatient('Alias');
        $final = $this->makePatient('Final');
        $service = app(PatientMergeService::class);

        $this->assertNotContains('loyalty_cards', array_column($service->preview($alias, $final)['moves'], 'table'));
        $merge = $service->merge($alias, $final, $this->admin, 'Duplicado de prueba.');

        $this->assertSame(0, $merge->items()->where('table_name', 'like', 'loyalty_%')->count());
        $this->assertSame(0, LoyaltyCard::count());
    }
}

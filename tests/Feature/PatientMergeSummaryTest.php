<?php

namespace Tests\Feature;

use App\Domain\Patients\Contracts\PatientMergeParticipant;
use App\Domain\Patients\Contracts\SummarizesPatientMerge;
use App\Domain\Patients\Services\PatientMergeService;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\PatientMerge;
use App\Models\PatientMergeItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * El resumen guardado de una unificación (patient_merges.summary → pestaña "Unificaciones") incluye
 * lo que aporta cada participante externo (p. ej. la tarjeta de puntos de Caja), sin cambiar el
 * contrato PatientMergeParticipant: se usa su preview() tomado antes de mover, o su summary() si
 * implementa el contrato opcional SummarizesPatientMerge.
 */
class PatientMergeSummaryTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        FakeCardParticipant::$balance = 12.5;
        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'admin.'.Str::random(6).'@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::ADMIN->value, 'branch_id' => Branch::create(['name' => 'Sucursal Centro'])->id,
        ]);
    }

    public function test_el_resumen_incluye_al_participante_con_su_preview_tomado_antes_de_mover(): void
    {
        config(['patient_merge.participants' => [FakeCardParticipant::class]]);
        [$source, $target] = [$this->patient('Gizela'), $this->patient('Gisela')];
        $this->allergy($source);

        // La ventana de unificar ya lo mostraba.
        $preview = app(PatientMergeService::class)->preview($source, $target);
        $this->assertContains('Tarjeta falsa (12.50 pts)', array_column($preview['moves'], 'label'));

        $merge = app(PatientMergeService::class)->merge($source, $target, $this->admin, 'Duplicado para la prueba de resumen.');

        // El preview se tomó ANTES de merge() (que deja el saldo en cero), y no pisa lo propio.
        $this->assertSame(
            ['label' => 'Tarjeta falsa (12.50 pts)', 'moved' => 1, 'skipped' => 0, 'participant' => 'FakeCardParticipant'],
            $merge->summary['fake_cards'],
        );
        $this->assertSame(1, $merge->summary['patient_allergies']['moved']);
        $this->assertSame(1, $merge->items()->where('table_name', 'fake_cards')->where('mode', PatientMergeItem::DIRECT)->count());

        // La pestaña "Unificaciones" del Expediente lo muestra y la bitácora lo registra.
        $this->actingAs($this->admin)->get("/patients/{$target->id}/expediente")->assertInertia(fn (Assert $page) => $page
            ->where('merges.0.summary.fake_cards.label', 'Tarjeta falsa (12.50 pts)')
            ->where('merges.0.summary.patient_allergies.moved', 1));
        $this->assertDatabaseHas('audit_log', ['action' => 'PATIENT_MERGE', 'model_id' => $merge->id]);
        $this->assertArrayHasKey('fake_cards', \App\Models\AuditLog::where('action', 'PATIENT_MERGE')->sole()->new_values['summary']);
    }

    public function test_si_implementa_summary_se_usa_lo_real_despues_de_mover(): void
    {
        config(['patient_merge.participants' => [FakeSummarizingParticipant::class]]);
        [$source, $target] = [$this->patient('Gizela'), $this->patient('Gisela')];

        $merge = app(PatientMergeService::class)->merge($source, $target, $this->admin, 'Duplicado para la prueba de resumen.');

        $this->assertSame('Puntos que sí pasaron: 12.50', $merge->summary['fake_cards']['label']);
        $this->assertSame('FakeSummarizingParticipant', $merge->summary['fake_cards']['participant']);
    }

    public function test_sin_nada_que_aportar_no_agrega_renglon_y_una_tabla_repetida_no_pisa(): void
    {
        config(['patient_merge.participants' => [FakeCardParticipant::class, FakeClashingParticipant::class]]);
        FakeCardParticipant::$balance = 0.0; // sin tarjeta que mover: preview vacío
        [$source, $target] = [$this->patient('Gizela'), $this->patient('Gisela')];
        $this->allergy($source);

        $merge = app(PatientMergeService::class)->merge($source, $target, $this->admin, 'Duplicado para la prueba de resumen.');

        $this->assertArrayNotHasKey('fake_cards', $merge->summary);
        // Un participante que reporta una tabla propia del servicio no pisa su renglón.
        $this->assertSame(1, $merge->summary['patient_allergies']['moved']);
        $this->assertSame('Alergias del otro sistema', $merge->summary['patient_allergies#2']['label']);
    }

    private function patient(string $firstName): Patient
    {
        return Patient::create([
            'first_name' => $firstName, 'paternal_last_name' => 'Montoya', 'gender' => 'F', 'birth_date' => '1992-01-30',
            'state' => 'NO ESPECIFICADO', 'municipality' => 'NO ESPECIFICADO', 'phone_primary' => '5550155871',
        ]);
    }

    private function allergy(Patient $patient): void
    {
        $patient->allergies()->create(['substance' => 'Medio de contraste yodado']);
    }
}

/** Participante con solo el contrato base (como LoyaltyMergeParticipant de Caja). */
class FakeCardParticipant implements PatientMergeParticipant
{
    public static float $balance = 12.5;

    public function preview(Patient $source, Patient $target): array
    {
        return self::$balance > 0
            ? [['table' => 'fake_cards', 'label' => 'Tarjeta falsa ('.number_format(self::$balance, 2).' pts)', 'count' => 1]]
            : [];
    }

    public function merge(PatientMerge $merge, Patient $source, Patient $target): void
    {
        if (self::$balance <= 0) {
            return;
        }
        $merge->recordItems('fake_cards', [101]);
        self::$balance = 0.0; // después de mover, el alias ya no tiene saldo: el preview de ahora diría otra cosa
    }

    public function revert(PatientMerge $merge): void
    {
        $merge->markItemsReverted('fake_cards', $merge->pendingDirectIds('fake_cards'));
    }
}

/** Participante que además reporta lo que de verdad pasó. */
class FakeSummarizingParticipant extends FakeCardParticipant implements SummarizesPatientMerge
{
    private float $moved = 0.0;

    public function merge(PatientMerge $merge, Patient $source, Patient $target): void
    {
        $this->moved = self::$balance;
        parent::merge($merge, $source, $target);
    }

    public function summary(PatientMerge $merge, Patient $source, Patient $target): array
    {
        return [['table' => 'fake_cards', 'label' => 'Puntos que sí pasaron: '.number_format($this->moved, 2), 'count' => 1]];
    }
}

/** Participante cuyo renglón choca con una tabla propia del servicio. */
class FakeClashingParticipant implements PatientMergeParticipant
{
    public function preview(Patient $source, Patient $target): array
    {
        return [['table' => 'patient_allergies', 'label' => 'Alergias del otro sistema', 'count' => 2]];
    }

    public function merge(PatientMerge $merge, Patient $source, Patient $target): void {}

    public function revert(PatientMerge $merge): void {}
}

<?php

namespace Database\Seeders;

use App\Domain\Loyalty\Services\LoyaltyService;
use App\Models\LoyaltyCard;
use App\Models\LoyaltyPointMovement;
use App\Models\Payment;
use Database\Seeders\Concerns\SkipsWhenClinicLive;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * TARJETAS DE CLIENTE FRECUENTE de demostración (ficticias): a los primeros pacientes de Público
 * en General con cobros les da su tarjeta y los puntos que esos cobros ganaron, con la fecha de
 * cada cobro, para que /tarjetas, el expediente, la caja y el portal tengan saldos que mostrar.
 *
 * IDEMPOTENTE POR LÍNEA: un cobro que ya tiene su movimiento "gana" no se vuelve a acumular. Los
 * puntos se calculan con las reglas reales (LoyaltyService::pointsForLines, % del catálogo, con
 * IVA). No siembra con la base en vivo (clinic_live).
 */
class DemoLoyaltySeeder extends Seeder
{
    use SkipsWhenClinicLive;

    private const PATIENTS = 15;

    public function run(): void
    {
        if ($this->skipWhenClinicLive()) {
            return;
        }
        if (! $this->claimSeedLock('demo_loyalty', 600)) {
            return; // otra instancia del arranque lo está sembrando
        }

        $public = app(LoyaltyService::class)->publicPayer();
        if (! $public) {
            $this->command?->warn('DemoLoyaltySeeder: no existe el convenio Público en General.');

            return;
        }

        $patientIds = DB::table('payments')
            ->join('payment_study', 'payment_study.payment_id', '=', 'payments.id')
            ->join('studies', 'studies.id', '=', 'payment_study.study_id')
            ->where('studies.payer_id', $public->id)
            ->where('payments.is_drill', false)
            ->orderBy('studies.patient_id')
            ->distinct()
            ->limit(self::PATIENTS)
            ->pluck('studies.patient_id');

        $accrued = 0;
        foreach ($patientIds as $i => $patientId) {
            $payments = Payment::query()
                ->where('is_drill', false)
                ->whereHas('studies', fn ($q) => $q->where('patient_id', $patientId)->where('payer_id', $public->id))
                ->with('categories')
                ->orderBy('created_at')
                ->get();

            foreach ($payments as $payment) {
                $accrued += self::recordFor($payment) ? 1 : 0;
            }

            // La mitad de las tarjetas ya se imprimió.
            $card = LoyaltyCard::where('patient_id', $patientId)->first();
            if ($card && $i % 2 === 0 && ! $card->printed_at) {
                $card->forceFill(['printed_at' => $card->issued_on?->copy()->addDay()->setTime(12, 0) ?? Carbon::now()])->save();
            }
        }

        $this->command?->info("DemoLoyaltySeeder: {$accrued} acumulaciones en ".count($patientIds).' tarjetas.');
    }

    /**
     * Movimientos de UN cobro de Público en General, con su fecha: primero el canje (si hubo) y
     * después lo ganado. Devuelve false si ya estaban (idempotente) o si no hay nada que registrar.
     */
    public static function recordFor(Payment $payment, float $redeemed = 0.0): bool
    {
        if (LoyaltyPointMovement::where('payment_id', $payment->id)->exists()) {
            return false;
        }

        $payment->loadMissing('categories', 'studies', 'tenders');
        $patientId = $payment->studies->first()?->patient_id;
        if (! $patientId) {
            return false;
        }

        // Misma regla que la caja: acumula lo realmente cobrado (sin cortesía ni puntos).
        $total = (float) $payment->total;
        $notPaid = (float) $payment->tenders->whereIn('method', ['cortesia', 'puntos'])->sum('amount');
        $paid = $total > 0 ? max(0.0, ($total - $notPaid) / $total) : 0.0;
        $points = app(LoyaltyService::class)->pointsForLines($payment->categories
            ->map(fn ($c) => ['study_type_id' => $c->study_type_id, 'amount' => (float) $c->amount * $paid])->all());
        if ($points <= 0 && $redeemed <= 0) {
            return false; // nada que registrar: la tarjeta nace con su primer movimiento
        }

        $at = Carbon::parse($payment->created_at);
        $card = LoyaltyCard::firstOrCreate(
            ['patient_id' => $patientId],
            ['active' => true, 'issued_on' => $at->toDateString(), 'origin' => 'caja'],
        );

        $base = [
            'loyalty_card_id' => $card->id,
            'occurred_on' => $at->toDateString(),
            'payment_id' => $payment->id,
            'user_id' => $payment->collected_by,
            'origin' => 'pos',
            'reference' => (string) $payment->receipt_folio,
        ];

        if ($redeemed > 0) {
            $m = new LoyaltyPointMovement($base + ['type' => LoyaltyPointMovement::TYPE_REDEEM, 'points' => -round($redeemed, 2), 'concept' => 'Canje en cobro']);
            $m->created_at = $at;
            $m->updated_at = $at;
            $m->save();
        }

        if ($points > 0) {
            $m = new LoyaltyPointMovement($base + ['type' => LoyaltyPointMovement::TYPE_EARN, 'points' => $points, 'concept' => 'Cobro de estudios']);
            $m->created_at = $at->copy()->addSecond();
            $m->updated_at = $at->copy()->addSecond();
            $m->save();
        }

        return true;
    }
}

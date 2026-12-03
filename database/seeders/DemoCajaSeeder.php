<?php

namespace Database\Seeders;

use App\Domain\Billing\Services\ReceiptFolioService;
use App\Domain\Loyalty\Services\LoyaltyService;
use App\Domain\Reports\CashCutService;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\CashCut;
use App\Models\DiscountReason;
use App\Models\IncomeEntry;
use App\Models\LoyaltyCard;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\PaymentCategory;
use App\Models\PaymentTender;
use App\Models\PaymentTenderCover;
use App\Models\PriceList;
use App\Models\Study;
use App\Models\StudyCost;
use App\Models\StudyType;
use App\Models\User;
use Database\Seeders\Concerns\SkipsWhenClinicLive;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * CAJA DE DEMOSTRACIÓN (ficticia): el corte de HOY y de los 6 días anteriores con los casos que la
 * caja vive a diario: mixtos con "qué ampara", cortesías, convenio, transferencias, tarjeta, un
 * descuento aprobado por Admin, canje de puntos de cliente frecuente y algún caso en "Revisar"
 * (folio dudoso, mixto sin "qué ampara"). Hoy, además, un simulacro. Los cobros de Público en
 * General acumulan puntos con las reglas reales (DemoLoyaltySeeder::recordFor).
 *
 * IDEMPOTENTE POR LÍNEA: cada cobro lleva en `payments.reference` (columna heredada de la forma
 * única, que ya no se muestra: el detalle vive en payment_tenders) la clave
 * "DEMO-CAJA <fecha> <caso>", para no ensuciar las notas que ven el cajero y el recibo; si
 * ya existe, no se repite. Un corte ya CERRADO no recibe cobros nuevos. Los días pasados quedan
 * cerrados (cierre automático), como si hubiera corrido el de las 23:59; el de hoy queda abierto.
 * No siembra con la base en vivo (clinic_live) ni enciende banderas.
 *
 * La aritmética es la del cobro real: subtotal de catálogo, descuento prorrateado, IVA 16 %.
 */
class DemoCajaSeeder extends Seeder
{
    use SkipsWhenClinicLive;

    public const MARKER = 'Demo caja';

    /** Prefijo de la clave de idempotencia en payments.reference. */
    public const KEY_PREFIX = 'DEMO-CAJA';

    private const DAYS_BACK = 6;

    /**
     * Casos por día. `days` = en qué días (0 = hoy) aparece; null = todos.
     *
     * @var array<string, array<string, mixed>>
     */
    private const CASES = [
        'mixto-efectivo-debito' => ['hour' => 9, 'services' => 2, 'tenders' => [['efectivo', 0.55, 'split'], ['debito', 0.45, 'split']], 'cash_extra' => 40],
        'cortesia' => ['hour' => 10, 'services' => 1, 'tenders' => [['cortesia', 1.0]]],
        'convenio' => ['hour' => 11, 'services' => 1, 'payer' => 'convenio', 'tenders' => [['credito_convenio', 1.0]], 'intent' => 'CD'],
        'transferencia' => ['hour' => 12, 'services' => 1, 'tenders' => [['transferencia', 1.0]], 'intent' => 'CD', 'folio' => 'auto'],
        'efectivo' => ['hour' => 13, 'services' => 1, 'tenders' => [['efectivo', 1.0]], 'cash_extra' => 60],
        'tarjeta' => ['hour' => 15, 'services' => 1, 'tenders' => [['credito', 1.0]], 'intent' => 'PG', 'card' => true],
        'descuento-aprobado' => ['hour' => 16, 'services' => 1, 'tenders' => [['efectivo', 1.0]], 'discount' => 15, 'days' => [0, 3]],
        'folio-dudoso' => ['hour' => 17, 'services' => 1, 'tenders' => [['efectivo', 1.0]], 'folio' => 'ver con contabilidad', 'days' => [0, 2]],
        'mixto-sin-ampara' => ['hour' => 17, 'services' => 1, 'tenders' => [['efectivo', 0.5, 'none'], ['transferencia', 0.5, 'none']], 'days' => [1]],
        'simulacro' => ['hour' => 18, 'services' => 1, 'tenders' => [['efectivo', 1.0]], 'drill' => true, 'days' => [0]],
        // Canje: el paciente con más saldo paga hasta el 40 % con puntos; el resto en efectivo.
        'canje-puntos' => ['hour' => 14, 'services' => 1, 'tenders' => [['puntos', 0.4], ['efectivo', 0.6]], 'canje' => true, 'days' => [0, 2]],
    ];

    public function run(): void
    {
        if ($this->skipWhenClinicLive()) {
            return;
        }
        // Cloud Run puede levantar dos contenedores: solo uno siembra (las líneas no son atómicas).
        if (! $this->claimSeedLock('demo_caja', 600)) {
            return;
        }

        $branch = Branch::where('name', 'Sucursal Centro')->first() ?? Branch::orderBy('id')->first();
        $public = Payer::where('name', 'Público en General')->first();
        $convenio = Payer::where('name', 'Aseguradora Demo')->first()
            ?? Payer::where('id', '!=', $public?->id)->orderBy('id')->first();
        $cashiers = User::where('is_demo', true)
            ->whereIn('role', [UserRole::RECEPCION, UserRole::ADMINISTRATIVO])->orderBy('role')->get();
        $admin = User::where('is_demo', true)->where('role', UserRole::ADMIN)->first();
        $types = StudyType::where('active', true)->orderBy('id')->limit(40)->get();
        $patients = Patient::orderBy('id')->limit(300)->get();

        if (! $branch || ! $public || ! $convenio || $cashiers->isEmpty() || $types->count() < 2 || $patients->isEmpty()) {
            $this->command?->warn('DemoCajaSeeder: faltan catálogos, usuarios demo o pacientes; corre DatabaseSeeder primero.');

            return;
        }

        // Primero las tarjetas de cliente frecuente de la historia demo (saldos para el canje).
        $this->call(DemoLoyaltySeeder::class);
        $loyalty = app(LoyaltyService::class);

        $prices = PriceList::all()->groupBy('study_type_id')->map(fn ($g) => $g->keyBy('payer_id'));
        $discountReason = DiscountReason::orderBy('id')->first();
        $cuts = app(CashCutService::class);
        $today = Carbon::today();
        $created = 0;
        $seq = 0;

        for ($back = self::DAYS_BACK; $back >= 0; $back--) {
            $day = $today->copy()->subDays($back);
            $date = $day->toDateString();

            foreach (self::CASES as $key => $case) {
                $seq++;
                if (isset($case['days']) && ! in_array($back, $case['days'], true)) {
                    continue;
                }
                $lineKey = self::KEY_PREFIX." {$date} {$key}";
                if (Payment::where('reference', $lineKey)->exists()) {
                    continue; // línea ya sembrada
                }
                $cashier = $cashiers[$seq % $cashiers->count()];
                if ($cuts->isClosed($cashier->id, $date)) {
                    continue; // un corte cerrado no recibe cobros
                }

                $patient = $patients[($seq * 7) % $patients->count()];
                $balance = 0.0;
                if ($case['canje'] ?? false) {
                    // El paciente de Público en General con más saldo (si nadie tiene, no hay canje).
                    $balances = $loyalty->balancesFor(LoyaltyCard::pluck('patient_id')->all());
                    arsort($balances);
                    $top = array_key_first($balances);
                    if ($top === null || $balances[$top] < 20) {
                        continue;
                    }
                    $patient = Patient::find($top);
                    $balance = (float) $balances[$top];
                }

                $this->charge($case, $key, $lineKey, $day, $back, $branch, isset($case['payer']) ? $convenio : $public,
                    $patient, $types, $prices, $cashier, $admin, $discountReason, $seq, $balance);
                $created++;
            }

            // Días pasados: cerrados como si hubiera corrido el cierre de las 23:59.
            if ($back > 0) {
                $cuts->closeAllForDate($date);
            }
        }

        $this->command?->info("DemoCajaSeeder: {$created} cobros de caja sembrados; días anteriores cerrados.");
    }

    private function charge(array $case, string $key, string $lineKey, Carbon $day, int $back, Branch $branch, Payer $payer,
        Patient $patient, $types, $prices, User $cashier, ?User $admin, ?DiscountReason $reason, int $seq, float $balance = 0.0): void
    {
        $at = $day->copy()->setTime($case['hour'], ($seq * 7) % 60);
        $picked = collect(range(0, $case['services'] - 1))->map(fn ($i) => $types[($seq * 3 + $i * 5) % $types->count()])->unique('id')->values();

        $study = new Study([
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => $payer->id,
            'study_date' => $at->copy()->subMinutes(20),
            'status' => $back > 0 ? StudyStatus::ENTREGADO : StudyStatus::EN_PROCESO,
            'notes' => self::MARKER,
        ]);
        $study->created_at = $at;
        $study->updated_at = $at;
        $study->saveQuietly();
        $study->studyTypes()->attach($picked->pluck('id')->all());

        $lines = [];
        foreach ($picked as $type) {
            $price = (float) ($prices->get($type->id)?->get($payer->id)?->price ?? $prices->get($type->id)?->first()?->price ?? 500);
            StudyCost::create([
                'study_id' => $study->id, 'study_type_id' => $type->id, 'price' => $price,
                'doctor_fee' => round($price * 0.20, 2), 'technician_fee' => round($price * 0.08, 2), 'material_cost' => 0,
            ]);
            $lines[] = ['key' => $study->id.':'.$type->id, 'type_id' => $type->id, 'price' => $price];
        }

        // Misma aritmética que PaymentController::store.
        $subtotal = array_sum(array_column($lines, 'price'));
        $discount = isset($case['discount']) ? round($subtotal * $case['discount'] / 100, 2) : 0.0;
        $net = $subtotal - $discount;
        $total = round($net * 1.16, 2);

        // Renglones: proporción del total; el último absorbe el redondeo. El efectivo guarda lo recibido.
        $tenders = [];
        $assigned = 0.0;
        foreach ($case['tenders'] as $i => $t) {
            $isLast = $i === count($case['tenders']) - 1;
            $amount = $isLast ? round($total - $assigned, 2) : round($total * $t[1], 2);
            $assigned += $amount;
            $tenders[] = ['method' => $t[0], 'amount' => $amount, 'covers' => $t[2] ?? 'all'];
        }
        if ($case['canje'] ?? false) {
            // El canje nunca pasa del saldo: lo que falte, en efectivo.
            $points = min(floor($balance * 100) / 100, $tenders[0]['amount']);
            $tenders[0]['amount'] = $points;
            $tenders[1]['amount'] = round($total - $points, 2);
        }
        $cashExtra = (float) ($case['cash_extra'] ?? 0);
        $hasCash = in_array('efectivo', array_column($tenders, 'method'), true);
        foreach ($tenders as $i => $t) {
            if ($t['method'] === 'efectivo' && $cashExtra > 0) {
                $tenders[$i]['amount'] = round($t['amount'] + $cashExtra, 2); // el cliente dio de más: hay cambio
                break;
            }
        }
        $sum = round(array_sum(array_column($tenders, 'amount')), 2);
        $dominant = collect($tenders)->sortByDesc('amount')->first();

        $folio = $case['folio'] ?? null;
        if ($folio === 'auto') {
            $folio = $back % 2 === 0 ? 'A-'.(5000 + $seq) : 'PENDIENTE';
        }

        $payment = new Payment([
            'branch_id' => $branch->id,
            'collected_by' => $cashier->id,
            'payment_method' => $dominant['method'],
            'card_last4' => ($case['card'] ?? false) ? str_pad((string) (1000 + $seq * 37 % 9000), 4, '0', STR_PAD_LEFT) : null,
            'card_bank' => ($case['card'] ?? false) ? 'BANCO DEMO' : null,
            'subtotal' => $subtotal,
            'tax' => round($net * 0.16, 2),
            'discount_amount' => $discount,
            'discount_type' => isset($case['discount']) ? 'percentage' : 'pesos',
            'discount_reason_id' => $discount > 0 ? $reason?->id : null,
            'discount_approved_by' => $discount > 0 ? $admin?->id : null,
            'total' => $total,
            'amount_tendered' => $hasCash ? $sum : null,
            'change_given' => $hasCash ? round($sum - $total, 2) : null,
            'receipt_folio' => app(ReceiptFolioService::class)->next(),
            'billing_folio' => $folio,
            'invoice_intent' => $case['intent'] ?? null,
            'is_drill' => (bool) ($case['drill'] ?? false),
            'reference' => $lineKey,
        ]);
        $payment->created_at = $at;
        $payment->updated_at = $at;
        $payment->save();
        $payment->studies()->attach($study->id);

        foreach ($tenders as $i => $t) {
            $tender = PaymentTender::create([
                'payment_id' => $payment->id,
                'method' => $t['method'],
                'amount' => $t['amount'],
                'card_last4' => $payment->card_last4,
                'card_bank' => $payment->card_bank,
                'reference' => $t['method'] === 'transferencia' ? 'SPEI-DEMO-'.$seq : null,
            ]);
            if (count($tenders) < 2 || $t['covers'] === 'none') {
                continue; // una sola forma ampara todo; el caso "sin ampara" se deja así a propósito
            }
            // Mixto: la primera forma ampara el primer servicio y la última el resto.
            $keys = count($lines) > 1
                ? ($i === 0 ? [$lines[0]['key']] : array_column(array_slice($lines, 1), 'key'))
                : [$lines[0]['key']];
            foreach ($keys as $k) {
                [$sid, $tid] = array_map('intval', explode(':', $k));
                PaymentTenderCover::create(['payment_tender_id' => $tender->id, 'study_id' => $sid, 'study_type_id' => $tid]);
            }
        }

        $factor = $subtotal > 0 ? $net / $subtotal : 1.0;
        foreach ($lines as $l) {
            PaymentCategory::create(['payment_id' => $payment->id, 'study_type_id' => $l['type_id'], 'amount' => round($l['price'] * $factor, 2)]);
        }

        // Cliente frecuente: Público en General acumula (y, si hubo, canjea antes de acumular).
        if (! $payment->is_drill && (int) $payer->id === (int) app(LoyaltyService::class)->publicPayer()?->id) {
            $redeemed = array_sum(array_map(fn ($t) => $t['method'] === 'puntos' ? $t['amount'] : 0, $tenders));
            DemoLoyaltySeeder::recordFor($payment, $redeemed);
        }

        // Ingreso: lo que no es cortesía ni puntos (el convenio sí es ingreso, por cobrar).
        $paidAmount = round($total - array_sum(array_map(fn ($t) => in_array($t['method'], ['cortesia', 'puntos'], true) ? $t['amount'] : 0, $tenders)), 2);
        if (! $payment->is_drill && $paidAmount > 0) {
            $income = new IncomeEntry([
                'payment_id' => $payment->id,
                'branch_id' => $branch->id,
                'user_id' => $cashier->id,
                'amount' => $paidAmount,
                'concept' => 'Cobro POS - Estudio #'.$study->id,
                'type' => 3,
            ]);
            $income->entry_date = $at;
            $income->created_at = $at;
            $income->updated_at = $at;
            $income->save();
        }
    }
}

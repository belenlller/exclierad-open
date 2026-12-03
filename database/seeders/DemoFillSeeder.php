<?php

namespace Database\Seeders;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\Equipment;
use App\Models\IncomeEntry;
use App\Models\Interpretation;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\PaymentCategory;
use App\Models\PriceList;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyCost;
use App\Models\StudyType;
use App\Models\User;
use Database\Seeders\Concerns\SkipsWhenClinicLive;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Llena la unidad principal con datos demo FICTICIOS (SIN PHI) para que el sistema se vea activo:
 * ~10 estudios/día (lista de trabajo, con cobros e interpretaciones) + ~10 citas/día (agenda)
 * en el rango semana pasada → esta semana → próxima semana. Pacientes nuevos + existentes.
 *
 * ADITIVO (no borra datos reales). IDEMPOTENTE por flag de finalización (demo_fill_done): si una
 * corrida murió a medias, limpia lo parcial (marca) y re-siembra. SIN Faker (prod corre --no-dev):
 * usa helpers nativos. Respeta la matemática del cobro (IVA 16% server-side).
 */
class DemoFillSeeder extends Seeder
{
    use SkipsWhenClinicLive;

    private const MARKER = 'Carga de demostración';
    private const STUDIES_PER_DAY = 10;
    private const AGENDA_PER_DAY = 10;
    private const NEW_PATIENTS = 120;

    private const FN_M = ['Juan', 'José', 'Luis', 'Carlos', 'Miguel', 'Jorge', 'Francisco', 'Ricardo', 'Roberto', 'Fernando', 'Alejandro', 'Antonio', 'Manuel', 'Pedro', 'Javier', 'Sergio', 'Eduardo', 'Raúl', 'Arturo', 'Héctor', 'Octavio', 'Tomás', 'David', 'Gerardo', 'Ramón'];
    private const FN_F = ['María', 'Guadalupe', 'Juana', 'Margarita', 'Verónica', 'Patricia', 'Rosa', 'Leticia', 'Elizabeth', 'Martha', 'Alejandra', 'Gabriela', 'Laura', 'Carmen', 'Ana', 'Sofía', 'Yolanda', 'Elena', 'Beatriz', 'Lucía', 'Norma', 'Silvia', 'Teresa', 'Adriana'];
    private const LN = ['Hernández', 'García', 'Martínez', 'López', 'González', 'Pérez', 'Rodríguez', 'Sánchez', 'Ramírez', 'Cruz', 'Flores', 'Gómez', 'Morales', 'Vázquez', 'Jiménez', 'Reyes', 'Torres', 'Díaz', 'Ortiz', 'Núñez', 'Domínguez', 'Aguilar', 'Mendoza', 'Castillo', 'Chávez', 'Orozco', 'Arreola', 'Fuentes', 'Ruiz', 'Salazar'];
    private const OCC = ['Empleado', 'Comerciante', 'Ama de casa', 'Jubilado', 'Agricultor', 'Maestro', 'Estudiante'];
    private const SPEC = ['Traumatología', 'Medicina Interna', 'Ortopedia', 'General', 'Neurología'];
    private const PMETHOD = ['efectivo', 'efectivo', 'debito', 'credito', 'transferencia'];
    private const SENTENCES = [
        'estructuras óseas y de tejidos blandos sin alteraciones agudas evidentes.',
        'silueta cardiomediastinal dentro de límites normales para la edad.',
        'no se observan colecciones ni masas que sugieran proceso activo.',
        'parénquima con densidad conservada y sin lesiones focales.',
        'espacios articulares conservados, sin datos de fractura ni luxación.',
        'sin evidencia de derrame ni consolidación en el momento del estudio.',
    ];

    private function pick(array $a)
    {
        return $a[array_rand($a)];
    }

    private function chance(int $pct): bool
    {
        return rand(1, 100) <= $pct;
    }

    public function run(): void
    {
        if ($this->skipWhenClinicLive()) {
            return;
        }

        if (Setting::get('demo_fill_done') === '1') {
            $this->command->warn('DemoFillSeeder: ya completado antes (flag demo_fill_done); no se re-siembra.');

            return;
        }
        if (! $this->claimSeedLock('demo_fill')) {
            return; // otra instancia está sembrando: su cleanupPartial no debe pisar lo que hace aquella
        }
        $this->cleanupPartial();

        // ── Resolver catálogos (tolerante a la BD viva de prod) ──────────────────
        $branch = Branch::where('name', 'Sucursal Centro')->first() ?? Branch::orderBy('id')->first();
        if (! $branch) {
            $this->command->error('DemoFillSeeder: no hay branches; aborto.');

            return;
        }

        $studyTypes = StudyType::where('active', true)->get();
        if ($studyTypes->isEmpty()) {
            $studyTypes = StudyType::all();
        }
        if ($studyTypes->isEmpty()) {
            $this->command->error('DemoFillSeeder: no hay tipos de estudio; aborto.');

            return;
        }
        $interpretables = $studyTypes->where('is_interpretable', true);

        $priceMap = PriceList::all()->groupBy('study_type_id')->map(fn ($g) => $g->keyBy('payer_id'));

        // Médico intérprete (radiologist_id / autor / aprobador).
        $radiologo = User::where('is_demo', true)->where('role', UserRole::MEDICO)->first()
            ?? User::where('role', UserRole::MEDICO)->first();
        if (! $radiologo) {
            $this->command?->error('DemoFillSeeder: no hay médico radiólogo (corre DemoUsersSeeder); aborto.');

            return;
        }

        // Cobradores.
        $cobradores = User::where('is_demo', true)
            ->whereIn('role', [UserRole::ADMIN, UserRole::ADMINISTRATIVO, UserRole::RECEPCION])->get();
        if ($cobradores->isEmpty()) {
            $cobradores = User::query()->limit(6)->get();
        }
        if ($cobradores->isEmpty()) {
            $cobradores = collect([$radiologo]);
        }

        // Pagadores: pool ponderado (favorece particular/público).
        $payers = Payer::where('active', true)->get();
        if ($payers->isEmpty()) {
            $payers = Payer::all();
        }
        $payerPool = collect();
        foreach ($payers as $p) {
            $weight = preg_match('/p[úu]blico|particular/i', (string) $p->name) ? 5 : 1;
            for ($w = 0; $w < $weight; $w++) {
                $payerPool->push($p);
            }
        }
        if ($payerPool->isEmpty()) {
            $payerPool = $payers;
        }

        // Equipos de la unidad (para la vista por recurso de la agenda).
        $equipos = Equipment::where('branch_id', $branch->id)->get();

        // Médicos que envían (referentes): reusar + completar.
        $doctores = Doctor::query()->where('active', true)->limit(15)->get();
        if ($doctores->count() < 8) {
            for ($i = $doctores->count(); $i < 8; $i++) {
                $doctores->push(Doctor::create([
                    'name' => 'Dr. '.$this->pick(self::FN_M).' '.$this->pick(self::LN),
                    'specialty' => $this->pick(self::SPEC),
                    'active' => true,
                ]));
            }
        }

        // ── Pool de pacientes: existentes + nuevos ───────────────────────────────
        $patientPool = Patient::inRandomOrder()->limit(80)->get();
        for ($i = 0; $i < self::NEW_PATIENTS; $i++) {
            $male = (bool) rand(0, 1);
            $fn = $male ? $this->pick(self::FN_M) : $this->pick(self::FN_F);
            $ln1 = $this->pick(self::LN);
            $reg = Carbon::now()->subDays(rand(0, 400));
            $patient = new Patient([
                'first_name' => $fn,
                'paternal_last_name' => $ln1,
                'maternal_last_name' => $this->pick(self::LN),
                'gender' => $male ? 'Masculino' : 'Femenino',
                'birth_date' => Carbon::now()->subYears(rand(2, 88))->subDays(rand(0, 364))->format('Y-m-d'),
                'municipality' => brand('default_municipality') ?: 'NO ESPECIFICADO',
                'state' => brand('default_state') ?: 'NO ESPECIFICADO',
                'phone_primary' => '55'.str_pad((string) rand(0, 99999999), 8, '0', STR_PAD_LEFT),
                'email' => $this->chance(40) ? Str::slug($fn.'.'.$ln1).rand(1, 999).'@demo.test' : null,
                'occupation' => $this->pick(self::OCC),
                'referred_by' => 'Carga demo',
            ]);
            $patient->created_at = $reg;
            $patient->updated_at = $reg;
            $patient->save();
            $patientPool->push($patient);
        }

        // ── Rango: semana pasada → esta → próxima (hoy ±10 días) ─────────────────
        $today = Carbon::now()->startOfDay();
        $start = $today->copy()->subDays(10);
        $end = $today->copy()->addDays(10);

        $folio = 900000 + rand(0, 9000);
        $nStudies = 0;
        $nAgenda = 0;
        $nPagos = 0;
        $eqIdx = 0;

        $this->command->info("DemoFillSeeder: sembrando {$start->toDateString()} → {$end->toDateString()} en {$branch->name}...");

        for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
            $isPast = $d->lt($today);
            $isToday = $d->isSameDay($today);

            // ── 10 estudios de LISTA DE TRABAJO ──────────────────────────────────
            for ($i = 0; $i < self::STUDIES_PER_DAY; $i++) {
                $fecha = $d->copy()->setTime(rand(8, 18), $this->pick([0, 15, 30, 45]));

                if ($isPast) {
                    $status = $this->pick([
                        StudyStatus::ENTREGADO, StudyStatus::ENTREGADO, StudyStatus::PARA_ENTREGA,
                        StudyStatus::PARA_ENTREGA, StudyStatus::APROBADO, StudyStatus::APROBADO,
                        StudyStatus::EN_REVISION, StudyStatus::EN_PROCESO,
                    ]);
                    $shouldPay = $this->chance(85);
                } elseif ($isToday) {
                    $status = $this->pick([
                        StudyStatus::EN_PROCESO, StudyStatus::EN_PROCESO, StudyStatus::EN_REVISION,
                        StudyStatus::PARA_ENTREGA, StudyStatus::GENERADO,
                    ]);
                    $shouldPay = $this->chance(55);
                } else {
                    $status = $this->pick([StudyStatus::AGENDADO, StudyStatus::AGENDADO, StudyStatus::EN_ESPERA]);
                    $shouldPay = false;
                }

                $this->makeStudy($branch, $patientPool->random(), $payerPool->random(), $studyTypes,
                    $interpretables, $priceMap, $doctores, $cobradores, $radiologo,
                    $fecha, $status, $shouldPay, null, $folio, $nPagos);
                $nStudies++;
            }

            // ── 10 CITAS de AGENDA (status AGENDADO con horario y equipo) ─────────
            for ($i = 0; $i < self::AGENDA_PER_DAY; $i++) {
                $startAt = $d->copy()->setTime(rand(8, 18), $this->pick([0, 15, 30, 45]));
                $endAt = $startAt->copy()->addMinutes($this->pick([30, 30, 45, 60]));
                $equipo = $equipos->isNotEmpty() ? $equipos[$eqIdx++ % $equipos->count()] : null;

                $this->makeStudy($branch, $patientPool->random(), $payerPool->random(), $studyTypes,
                    $interpretables, $priceMap, $doctores, $cobradores, $radiologo,
                    $startAt, StudyStatus::AGENDADO, false, [$equipo, $endAt], $folio, $nPagos);
                $nAgenda++;
            }
        }

        Setting::set('demo_fill_done', '1');
        $this->command->info("DemoFillSeeder listo: {$nStudies} estudios, {$nAgenda} citas, {$nPagos} pagos. Pacientes totales: ".Patient::count());
    }

    /** Borra cualquier dato demo marcado de una corrida previa incompleta (re-seed limpio). */
    private function cleanupPartial(): void
    {
        $sids = Study::where('notes', self::MARKER)->pluck('id');
        $pids = Payment::where('notes', self::MARKER)->pluck('id');
        if ($sids->isEmpty() && $pids->isEmpty()) {
            return;
        }
        DB::table('interpretations')->whereIn('study_id', $sids)->delete();
        DB::table('payment_categories')->whereIn('payment_id', $pids)->delete();
        DB::table('income_entries')->whereIn('payment_id', $pids)->delete();
        DB::table('payment_study')->whereIn('study_id', $sids)->delete();
        DB::table('study_costs')->whereIn('study_id', $sids)->delete();
        DB::table('study_study_type')->whereIn('study_id', $sids)->delete();
        DB::table('payments')->where('notes', self::MARKER)->delete();
        DB::table('studies')->where('notes', self::MARKER)->delete();
        DB::table('patients')->where('referred_by', 'Carga demo')->delete();
        $this->command->warn('DemoFillSeeder: limpieza de corrida parcial previa ('.$sids->count().' estudios).');
    }

    /**
     * Crea un estudio completo (con costos y, si aplica, pago, ingreso e interpretación).
     * $agenda = null para lista de trabajo; [equipo, $endAt] para cita de agenda.
     */
    private function makeStudy(Branch $branch, Patient $patient, Payer $payer, $studyTypes, $interpretables,
        $priceMap, $doctores, $cobradores, ?User $radiologo, Carbon $fecha, StudyStatus $status,
        bool $shouldPay, ?array $agenda, int &$folio, int &$nPagos): void
    {
        $types = $studyTypes->random(rand(1, min(2, $studyTypes->count())));

        $study = new Study([
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => $payer->id,
            'doctor_id' => $this->chance(70) ? $doctores->random()->id : null,
            // Realizó el estudio: un técnico demo (no la recepción ni el Admin).
            'technician_id' => $this->chance(85) ? (User::where('is_demo', true)->where('role', \App\Enums\UserRole::TECNICO)->inRandomOrder()->value('id')) : null,
            'radiologist_id' => $radiologo?->id,
            'equipment_id' => $agenda[0]->id ?? null,
            'study_date' => $fecha,
            'scheduled_end' => $agenda[1] ?? null,
            'status' => $status,
            'notes' => self::MARKER,
        ]);
        $study->created_at = $fecha;
        $study->updated_at = $fecha;
        $study->saveQuietly();
        $study->studyTypes()->attach($types->pluck('id')->all());

        $subtotal = 0.0;
        $costsByType = [];
        foreach ($types as $t) {
            $price = (float) ($priceMap->get($t->id)?->get($payer->id)?->price
                ?? $priceMap->get($t->id)?->first()?->price
                ?? rand(400, 4500));
            $subtotal += $price;
            $costsByType[$t->id] = $price;
            StudyCost::create([
                'study_id' => $study->id,
                'study_type_id' => $t->id,
                'price' => $price,
                'doctor_fee' => round($price * 0.20, 2),
                'technician_fee' => round($price * 0.08, 2),
                'material_cost' => 0.00,
            ]);
        }

        if ($shouldPay && $subtotal > 0) {
            $discount = $this->chance(15) ? round($subtotal * (rand(5, 20) / 100), 2) : 0.0;
            $net = $subtotal - $discount;
            $tax = round($net * 0.16, 2);
            $total = round($net * 1.16, 2);
            $cobrador = $cobradores->random();
            $pagoFecha = $fecha->copy()->addMinutes(rand(10, 180));

            $payment = new Payment([
                'branch_id' => $branch->id,
                'collected_by' => $cobrador->id,
                'payment_method' => $this->pick(self::PMETHOD),
                'subtotal' => $subtotal,
                'tax' => $tax,
                'discount_amount' => $discount,
                'discount_type' => 'pesos',
                'total' => $total,
                'billing_folio' => 'DF-'.(++$folio),
                'notes' => self::MARKER,
            ]);
            $payment->created_at = $pagoFecha;
            $payment->updated_at = $pagoFecha;
            $payment->save();
            $payment->studies()->attach($study->id);

            $factor = $subtotal > 0 ? ($net / $subtotal) : 1.0;
            foreach ($costsByType as $typeId => $price) {
                PaymentCategory::create([
                    'payment_id' => $payment->id,
                    'study_type_id' => $typeId,
                    'amount' => round($price * $factor, 2),
                ]);
            }

            $income = new IncomeEntry([
                'payment_id' => $payment->id,
                'branch_id' => $branch->id,
                'user_id' => $cobrador->id,
                'amount' => $total,
                'concept' => 'Cobro POS - Estudio #'.$study->id,
                'type' => 3,
            ]);
            $income->entry_date = $pagoFecha;
            $income->created_at = $pagoFecha;
            $income->updated_at = $pagoFecha;
            $income->save();
            $nPagos++;
        }

        // Interpretación para estados clínicos avanzados con un tipo interpretable.
        $needsInterp = in_array($status, [StudyStatus::EN_REVISION, StudyStatus::REVISADO, StudyStatus::APROBADO, StudyStatus::PARA_ENTREGA, StudyStatus::ENTREGADO], true);
        $interpType = $types->firstWhere('is_interpretable', true);
        if ($needsInterp && $interpType) {
            $approved = in_array($status, [StudyStatus::APROBADO, StudyStatus::PARA_ENTREGA, StudyStatus::ENTREGADO], true);
            Interpretation::create([
                'study_id' => $study->id,
                'study_type_id' => $interpType->id,
                'user_id' => $radiologo?->id,
                ...\Database\Seeders\Concerns\DemoReportTexts::for($interpType->modality?->code, $interpType->name),
                'is_current' => true,
                'version' => 1,
                'status' => $approved ? 11 : 9,
                'approved_at' => $approved ? $fecha->copy()->addHours(2) : null,
                'approved_by' => $approved ? $radiologo?->id : null,
            ]);
        }
    }
}

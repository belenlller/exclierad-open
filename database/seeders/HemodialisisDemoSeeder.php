<?php

namespace Database\Seeders;

use App\Domain\Hemodialysis\DialysisScheduler;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\DialysisSchedule;
use App\Models\DialysisSession;
use App\Models\DialysisStation;
use App\Models\HemodialysisNote;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\PriceList;
use App\Models\StudyType;
use App\Models\User;
use App\Services\DocumentSealService;
use App\Support\Hemodialysis;
use Database\Seeders\Concerns\SkipsWhenClinicLive;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Hemodiálisis de DEMOSTRACIÓN, 100 % ficticia. Solo siembra en una instancia con la bandera
 * FEATURE_HEMODIALISIS encendida y con la base en modo demo (nunca con `clinic_live`).
 *
 *  1. Catálogo: modalidad «Hemodiálisis», sesiones por fístula y por catéter con precio por convenio,
 *     y seis sillones.
 *  2. Diez esquemas (L-M-V o M-J-S) de dos semanas atrás a cinco adelante. Las sesiones pasadas
 *     llevan nota cerrada (firmas y sello); la de hoy, un borrador.
 *
 * Idempotente: el catálogo con firstOrCreate y los esquemas solo si aún no hay ninguno. Sin Faker
 * (prod corre --no-dev): los valores salen de mt_rand con semilla fija.
 */
class HemodialisisDemoSeeder extends Seeder
{
    use SkipsWhenClinicLive;

    public function run(): void
    {
        if (! Hemodialysis::enabled()) {
            return;
        }
        if ($this->skipWhenClinicLive() || ! $this->claimSeedLock('hemodialisis_demo')) {
            return;
        }

        $branch = Branch::where('name', 'Sucursal Centro')->first() ?? Branch::orderBy('id')->first();
        $admin = User::where('role', UserRole::ADMIN)->orderByDesc('is_demo')->first();
        if (! $branch || ! $admin) {
            $this->command?->warn('HemodialisisDemoSeeder: faltan unidad o administrador; no se siembra.');

            return;
        }

        $types = $this->seedCatalog($branch);
        if (DialysisSchedule::exists()) {
            return;
        }

        $payers = Payer::where('active', true)->orderBy('id')->limit(3)->get();
        $stations = DialysisStation::where('branch_id', $branch->id)->where('active', true)->orderBy('sort_order')->get();
        $patients = Patient::vigentes()->orderBy('id')->limit(10)->get();
        $physician = User::where('role', UserRole::MEDICO)->orderByDesc('is_demo')->first();
        $nurse = User::where('role', UserRole::TECNICO)->orderByDesc('is_demo')->first() ?? $admin;
        if ($payers->isEmpty() || $patients->isEmpty()) {
            $this->command?->warn('HemodialisisDemoSeeder: faltan convenios o pacientes de demostración; solo se sembró el catálogo.');

            return;
        }

        // Lugares (turno, sillón, días) en orden: el turno 1 se llena primero, como en la unidad.
        $slots = [];
        foreach (array_keys(Hemodialysis::shifts()) as $shift) {
            foreach ($stations as $station) {
                $slots[] = [$shift, $station->id, [1, 3, 5]];
                $slots[] = [$shift, $station->id, [2, 4, 6]];
            }
        }

        $scheduler = app(DialysisScheduler::class);
        $from = today()->subWeeks(2)->startOfWeek();
        $to = today()->addWeeks(5)->endOfWeek();
        foreach ($patients->values() as $i => $patient) {
            [$shift, $stationId, $days] = $slots[$i] ?? $slots[0];
            $scheduler->createSchedule([
                'patient_id' => $patient->id,
                'branch_id' => $branch->id,
                'station_id' => isset($slots[$i]) ? $stationId : null,
                'study_type_id' => $types[$i % 3 === 2 ? 'cateter' : 'fistula']->id,
                'payer_id' => $payers[$i % $payers->count()]->id,
                'physician_id' => $physician?->id,
                'shift' => $shift,
                'weekdays' => $days,
                'starts_on' => $from->toDateString(),
                'ends_on' => $to->toDateString(),
                'notes' => 'Esquema de demostración',
            ], $admin);
        }

        $this->seedNotes($nurse, $physician ?? $admin);
    }

    /** @return array{fistula: StudyType, cateter: StudyType} */
    private function seedCatalog(Branch $branch): array
    {
        $modality = Modality::firstOrCreate(['code' => 'HD'], ['name' => 'Hemodiálisis']);
        $types = [
            'fistula' => StudyType::firstOrCreate(['name' => 'Hemodiálisis por fístula'], ['modality_id' => $modality->id, 'is_interpretable' => false, 'active' => true]),
            'cateter' => StudyType::firstOrCreate(['name' => 'Hemodiálisis por catéter'], ['modality_id' => $modality->id, 'is_interpretable' => false, 'active' => true]),
        ];
        foreach (Payer::where('active', true)->get() as $payer) {
            PriceList::firstOrCreate(['study_type_id' => $types['fistula']->id, 'payer_id' => $payer->id], ['price' => 1750]);
            PriceList::firstOrCreate(['study_type_id' => $types['cateter']->id, 'payer_id' => $payer->id], ['price' => 1900]);
        }
        foreach (range(1, 6) as $n) {
            DialysisStation::firstOrCreate(
                ['branch_id' => $branch->id, 'name' => "Sillón {$n}"],
                ['kind' => 'sillon', 'machine' => "Máquina de demostración {$n}", 'active' => true, 'sort_order' => $n],
            );
        }

        return $types;
    }

    /** Sesiones pasadas con nota cerrada y sellada; la de hoy, en borrador. */
    private function seedNotes(User $nurse, User $physician): void
    {
        mt_srand(2026);
        $seals = app(DocumentSealService::class);
        $today = today()->toDateString();
        $lastPost = [];

        $sessions = DialysisSession::with('study')->whereDate('session_date', '<=', $today)->orderBy('session_date')->get();
        foreach ($sessions as $session) {
            $study = $session->study;
            $dry = 58 + ($study->patient_id % 25);
            $pre = $dry + mt_rand(120, 380) / 100;
            $post = $pre - mt_rand(180, 330) / 100;
            $isToday = $session->session_date === $today;

            $note = HemodialysisNote::create([
                'study_id' => $study->id,
                'version' => 1,
                'is_current' => true,
                'user_id' => $nurse->id,
                'access_type' => $study->patient_id % 3 === 2 ? 'cvc_tunelizado' : 'fav',
                'access_site' => $study->patient_id % 3 === 2 ? 'Yugular derecha' : 'Antebrazo izquierdo',
                'dry_weight_kg' => $dry,
                'previous_post_weight_kg' => $lastPost[$study->patient_id] ?? null,
                'pre_weight_kg' => round($pre, 2),
                'post_weight_kg' => $isToday ? null : round($post, 2),
                'interdialytic_gain_kg' => isset($lastPost[$study->patient_id]) ? round($pre - $lastPost[$study->patient_id], 2) : null,
                'prescribed_minutes' => 240,
                'actual_minutes' => $isToday ? null : 240 - mt_rand(0, 3) * 5,
                'qb_ml_min' => 300 + mt_rand(0, 3) * 25,
                'qd_ml_min' => 500,
                'uf_goal_ml' => (int) round(($pre - $dry) * 1000, -1),
                'uf_real_ml' => $isToday ? null : (int) round(($pre - $post) * 1000, -1),
                'dialysate_temp_c' => 36.5,
                'conductivity_ms' => 14.0,
                'bicarbonate_mmol' => 32,
                'dialysate' => 'K 2.0 / Ca 2.5',
                'filter' => 'Dializador de demostración 1.8 m²',
                'filter_reuse' => 0,
                'anticoagulation' => 'hnf',
                'heparin_initial_ui' => 2000,
                'heparin_maintenance_ui' => 1000,
                'heparin_prestop_min' => 60,
                'pre_bp_sys' => mt_rand(130, 165),
                'pre_bp_dia' => mt_rand(75, 95),
                'pre_hr' => mt_rand(68, 92),
                'post_bp_sys' => $isToday ? null : mt_rand(115, 140),
                'post_bp_dia' => $isToday ? null : mt_rand(65, 85),
                'post_hr' => $isToday ? null : mt_rand(66, 88),
                'started_at' => '07:40',
                'ended_at' => $isToday ? null : '11:35',
                'incidents' => mt_rand(1, 6) === 1 ? ['calambres'] : null,
                'medical_evolution' => $isToday ? null : 'Paciente estable durante la sesión; tolera ultrafiltración. Sin datos de sobrecarga.',
                'prognosis' => $isToday ? null : 'Reservado a evolución',
            ]);

            if ($isToday) {
                $study->update(['status' => StudyStatus::EN_PROCESO]);

                continue;
            }

            $signedAt = Carbon::parse($session->session_date.' 11:45');
            $note->update([
                'nurse_signed_by' => $nurse->id, 'nurse_signed_at' => $signedAt,
                'physician_signed_by' => $physician->id, 'physician_signed_at' => $signedAt->copy()->addMinutes(20),
            ]);
            $seals->seal($note, $note->sealPayload());
            $study->update(['status' => StudyStatus::APROBADO]);
            $lastPost[$study->patient_id] = round($post, 2);
        }
    }
}

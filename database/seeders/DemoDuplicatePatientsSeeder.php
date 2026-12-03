<?php

namespace Database\Seeders;

use App\Domain\Patients\Services\PatientMergeService;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\PatientMerge;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Database\Seeders\Concerns\SkipsWhenClinicLive;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Expedientes DUPLICADOS de demostración (ficticios, sin PHI) para mostrar la unificación:
 *  - 4 pares por unificar: nombre permutado, un dígito de teléfono distinto, un acento faltante y
 *    misma fecha de nacimiento con un error de captura.
 *  - 1 par ya unificado (con su historial, lo movido y la cola PACS pendiente) para mostrar la reversión.
 *
 * Idempotente por renglón: cada paciente se identifica por su correo ficticio (no por el nombre:
 * en MySQL "Martin" y "Martín" son iguales para la intercalación y el duplicado no se crearía).
 * Sus estudios solo se crean junto con el paciente; la unificación demo solo si nunca existió
 * (si alguien la revierte en el demo, no se vuelve a unificar). No siembra con clinic_live.
 */
class DemoDuplicatePatientsSeeder extends Seeder
{
    use SkipsWhenClinicLive;

    private const PAIRS = [
        'permutado' => [
            ['first_name' => 'Ricardo', 'paternal_last_name' => 'Salinas', 'maternal_last_name' => 'Prado', 'gender' => 'M',
                'birth_date' => '1979-03-14', 'phone_primary' => '5550142233', 'email' => 'ricardo.salinas@ejemplo.test'],
            ['first_name' => 'Ricardo', 'paternal_last_name' => 'Prado', 'maternal_last_name' => 'Salinas', 'gender' => 'M',
                'birth_date' => '1979-03-14', 'phone_primary' => '5550142233', 'email' => 'r.prado.salinas@ejemplo.test'],
        ],
        'telefono' => [
            ['first_name' => 'Adriana', 'paternal_last_name' => 'Villaseñor', 'maternal_last_name' => 'Quiroga', 'gender' => 'F',
                'birth_date' => '1988-07-02', 'phone_primary' => '5550187421', 'email' => 'adriana.villasenor@ejemplo.test'],
            ['first_name' => 'Adriana', 'paternal_last_name' => 'Villaseñor', 'maternal_last_name' => 'Quiroga', 'gender' => 'F',
                'birth_date' => '1988-07-02', 'phone_primary' => '5550187427', 'email' => 'adri.vq@ejemplo.test'],
        ],
        'acento' => [
            ['first_name' => 'Martín', 'paternal_last_name' => 'Ibáñez', 'maternal_last_name' => 'Cervantes', 'gender' => 'M',
                'birth_date' => '1965-11-23', 'phone_primary' => '5550193310', 'email' => 'martin.ibanez@ejemplo.test'],
            ['first_name' => 'Martin', 'paternal_last_name' => 'Ibanez', 'maternal_last_name' => 'Cervantes', 'gender' => 'M',
                'birth_date' => '1965-11-23', 'phone_primary' => '5550120098', 'email' => 'mibanez.c@ejemplo.test'],
        ],
        'fecha' => [
            ['first_name' => 'Gisela', 'paternal_last_name' => 'Montoya', 'maternal_last_name' => 'Ruelas', 'gender' => 'F',
                'birth_date' => '1992-01-30', 'phone_primary' => '5550155871', 'email' => 'gisela.montoya@ejemplo.test'],
            ['first_name' => 'Gizela', 'paternal_last_name' => 'Montoya', 'maternal_last_name' => 'Ruelas', 'gender' => 'F',
                'birth_date' => '1992-01-30', 'phone_primary' => '5550166402', 'email' => 'gmontoya.r@ejemplo.test'],
        ],
    ];

    /** Par que se deja YA unificado (el segundo queda como alias del primero). */
    private const MERGED_PAIR = [
        ['first_name' => 'Octavio', 'paternal_last_name' => 'Reyna', 'maternal_last_name' => 'Lozano', 'gender' => 'M',
            'birth_date' => '1971-05-09', 'phone_primary' => '5550178840', 'email' => 'octavio.reyna@ejemplo.test'],
        ['first_name' => 'Octavio', 'paternal_last_name' => 'Reina', 'maternal_last_name' => 'Lozano', 'gender' => 'M',
            'birth_date' => '1971-05-09', 'phone_primary' => '5550178840', 'email' => 'oreina.lozano@ejemplo.test'],
    ];

    public function run(): void
    {
        if ($this->skipWhenClinicLive()) {
            return;
        }
        if (! $this->claimSeedLock('demo_duplicates', 600)) {
            return; // otra instancia del arranque lo está sembrando (firstOrCreate no es atómico)
        }

        $branch = Branch::orderBy('id')->first();
        $payer = Payer::orderBy('id')->first();
        $studyType = StudyType::where('active', true)->orderBy('id')->first() ?? StudyType::orderBy('id')->first();
        if (! $branch || ! $payer || ! $studyType) {
            $this->command?->warn('DemoDuplicatePatientsSeeder: faltan catálogos (unidad, convenio o estudio); corre DemoCatalogSeeder primero.');

            return;
        }
        $catalog = compact('branch', 'payer', 'studyType');

        $day = 2;
        foreach (self::PAIRS as $pair) {
            // El original con un estudio entregado; el duplicado con una cita próxima en la agenda.
            $this->patient($pair[0], $catalog, -20 - $day, StudyStatus::ENTREGADO);
            $this->patient($pair[1], $catalog, $day, StudyStatus::AGENDADO);
            $day++;
        }

        $kept = $this->patient(self::MERGED_PAIR[0], $catalog, -40, StudyStatus::ENTREGADO);
        // El alias trae un estudio con imágenes en el PACS: muestra la cola de reubicación pendiente.
        $alias = $this->patient(self::MERGED_PAIR[1], $catalog, -12, StudyStatus::ENTREGADO, '1.2.826.0.1.3680043.8.498.20261021.1');

        if (PatientMerge::where('source_patient_id', $alias->id)->exists()) {
            return;
        }
        $admin = User::where('is_demo', true)->where('role', UserRole::ADMIN)->orderBy('id')->first();
        if (! $admin) {
            $this->command?->warn('DemoDuplicatePatientsSeeder: sin cuenta demo de Admin; el par unificado queda sin unificar.');

            return;
        }

        $merges = app(PatientMergeService::class);
        $finder = app(\App\Domain\Patients\Services\DuplicateFinder::class);
        $merges->merge(
            $alias,
            $kept,
            $admin,
            'Demo: la misma persona se registró dos veces en recepción (Reyna / Reina).',
            $finder->score(\App\Domain\Patients\Services\DuplicateFinder::attributesOf($kept), $alias),
        );
    }

    private function patient(array $data, array $catalog, int $daysFromToday, StudyStatus $status, ?string $pacsUid = null): Patient
    {
        $patient = Patient::firstOrCreate(['email' => $data['email']], $data + [
            'state' => brand('default_state') ?: 'NO ESPECIFICADO',
            'municipality' => brand('default_municipality') ?: 'NO ESPECIFICADO',
            'occupation' => 'Demo',
            'referred_by' => 'Demo: expedientes duplicados',
        ]);

        if ($patient->wasRecentlyCreated) {
            $date = Carbon::today()->addDays($daysFromToday)->setTime(10, 30);
            $study = Study::create([
                'patient_id' => $patient->id,
                'pacs_study_uid' => $pacsUid,
                'branch_id' => $catalog['branch']->id,
                'payer_id' => $catalog['payer']->id,
                'study_date' => $date,
                'scheduled_end' => (clone $date)->addMinutes(30),
                'status' => $status,
                'notes' => 'Demo: expedientes duplicados',
            ]);
            $study->studyTypes()->attach($catalog['studyType']->id);
        }

        return $patient;
    }
}

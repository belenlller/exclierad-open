<?php

namespace Database\Seeders;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Database\Seeders\Concerns\SkipsWhenClinicLive;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Demo de la «Ilustración para paciente»: una paciente FICTICIA con una mastografía diagnóstica en
 * proceso, asignada al radiólogo demo y vinculada al estudio público de cuatro vistas de la colección
 * CMMD (TCIA, CC BY 4.0; cita obligatoria en `datos-demo-dicom/07-mastografia-4-vistas/FUENTE.txt`).
 *
 * Solo enlaza el UID (`demo.mastografia_uid`, DEMO_MASTOGRAFIA_UID): las imágenes las sube
 * `datos-demo-dicom/cargar-demo.sh` al Orthanc del demo (fuera del repo). Sin ellas, la pestaña dice que el PACS no
 * devolvió vistas; no revienta. En el demo público, después de sembrar hay que volver a capturar la foto base
 * (`demo:restablecer --capturar`, justo tras una limpieza) para que la paciente sobreviva a las limpiezas.
 *
 * No siembra el consentimiento: firmarlo en pantalla es parte del demo, y un consentimiento sembrado
 * ya firmado le quitaría el sentido al candado. Tampoco toca la bandera de la función.
 *
 * Idempotente por el correo ficticio de la paciente; con la base en vivo no siembra nada.
 */
class DemoMammographySeeder extends Seeder
{
    use SkipsWhenClinicLive;

    /** StudyInstanceUID público del estudio CMMD de cuatro vistas (datos-demo-dicom/07-mastografia-4-vistas/SERIES.csv). */
    public const PACS_STUDY_UID = '1.3.6.1.4.1.14519.5.2.1.1239.1759.293447705219942264242626011294';

    public const PATIENT_EMAIL = 'mastografia.demo@ejemplo.test';

    public function run(): void
    {
        if ($this->skipWhenClinicLive()) {
            return;
        }
        if (Patient::where('email', self::PATIENT_EMAIL)->exists()) {
            return;
        }

        $type = StudyType::where('name', 'Mastografía diagnóstica')->first();
        $branch = Branch::where('name', 'Sucursal Centro')->first() ?? Branch::orderBy('id')->first();
        $payer = Payer::orderBy('id')->first();
        $radiologo = User::where('is_demo', true)->where('role', UserRole::MEDICO)->orderBy('id')->first();
        if (! $type || ! $branch || ! $payer) {
            $this->command?->warn('DemoMammographySeeder: faltan catálogos (Mastografía diagnóstica, unidad o convenio); corre DemoCatalogSeeder primero.');

            return;
        }

        $patient = Patient::create([
            'first_name' => 'Elena',
            'paternal_last_name' => 'Demostración',
            'maternal_last_name' => 'Mastografía',
            'gender' => 'F',
            'birth_date' => '1968-04-12',
            'phone_primary' => '5550100200',
            'email' => self::PATIENT_EMAIL,
            'state' => brand('default_state') ?: 'NO ESPECIFICADO',
            'municipality' => brand('default_municipality') ?: 'NO ESPECIFICADO',
            'occupation' => 'Demo',
            'referred_by' => 'Demo: ilustración para paciente',
        ]);

        $date = Carbon::today()->setTime(9, 30);
        $study = Study::create([
            'patient_id' => $patient->id,
            'pacs_study_uid' => (string) config('demo.mastografia_uid', self::PACS_STUDY_UID),
            'branch_id' => $radiologo?->branch_id ?? $branch->id,
            'payer_id' => $payer->id,
            'radiologist_id' => $radiologo?->id,
            'study_date' => $date,
            'scheduled_end' => (clone $date)->addMinutes(20),
            // En proceso: aparece en la bandeja de Procedimientos del radiólogo.
            'status' => StudyStatus::EN_PROCESO,
            'notes' => 'Demo: ilustración para paciente (imágenes públicas CMMD, CC BY 4.0)',
        ]);
        $study->studyTypes()->attach($type->id);
    }
}

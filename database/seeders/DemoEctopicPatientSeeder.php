<?php

namespace Database\Seeders;

use App\Enums\StudyStatus;
use App\Models\Branch;
use App\Models\Interpretation;
use App\Models\MedicalCatalog;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Study;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\Concerns\SkipsWhenClinicLive;
use Illuminate\Database\Seeder;

/**
 * Paciente DEMO (sin PHI) para probar el "Residente IA": mujer con un EMBARAZO ECTÓPICO seguido desde
 * la semana 4, con 8 estudios interpretados y aprobados (3 US, 1 placa de abdomen, 4 RM) y diagnósticos
 * CIE-11 si la instalación cargó ese catálogo (no viene en el repositorio; sin él, los estudios quedan sin
 * diagnósticos codificados). El estudio más reciente queda con fecha de hoy para que aparezca en la bandeja médica;
 * los demás son el histórico que lee el Residente IA. Idempotente (flag demo_ectopic_done).
 */
class DemoEctopicPatientSeeder extends Seeder
{
    use SkipsWhenClinicLive;

    public function run(): void
    {
        if ($this->skipWhenClinicLive()) {
            return;
        }

        $branch = Branch::where('name', 'Sucursal Centro')->first() ?? Branch::orderBy('id')->first();
        $doctor = User::where('is_demo', true)->where('role', \App\Enums\UserRole::RADIOLOGO_MAESTRO)->first()
            ?? User::where('is_demo', true)->where('role', \App\Enums\UserRole::MEDICO)->first();
        if (! $branch || ! $doctor) {
            $this->command->warn('DemoEctopicPatientSeeder: falta branch o doctor; se omite.');
            return;
        }

        $patient = Patient::firstOrCreate(
            ['first_name' => 'Valentina', 'paternal_last_name' => 'Núñez', 'maternal_last_name' => 'DEMO'],
            [
                'gender' => 'F',
                'birth_date' => Carbon::now()->subYears(28)->toDateString(),
                'state' => brand('default_state') ?: 'NO ESPECIFICADO',
                'municipality' => brand('default_municipality') ?: 'NO ESPECIFICADO',
                'address' => 'Domicilio demo', 'phone_primary' => '5500000000', 'phone_secondary' => '',
                'occupation' => 'Demo', 'civil_status' => 'Soltera',
                'email' => 'paciente.demo@ejemplo.test', 'referred_by' => 'Demo IA',
                'medical_history' => 'Paciente DEMO para pruebas del Residente IA (embarazo ectópico).',
            ],
        );
        // Asegura que la paciente quede INDEXADA en Meilisearch (para el autocomplete). Idempotente.
        try { $patient->searchable(); } catch (\Throwable $e) { /* sin Scout configurado: no bloquea */ }

        // Los 8 estudios se crean una sola vez (la indexación de arriba sí corre en cada deploy).
        if (Setting::get('demo_ectopic_done') === '1') {
            return;
        }

        // Evolución (días relativos a hoy; el último = hoy para que aparezca en la bandeja).
        // El tipo de estudio se resuelve por modalidad + nombre (los IDs difieren entre entornos).
        $studies = [
            [
                'days' => -35, 'mod' => 'US', 'like' => 'pélvico endovaginal', 'modality' => 'US Pélvico endovaginal', 'week' => 'Sem 4+3',
                'tecnica' => 'Ultrasonido pélvico endovaginal. β-hCG sérica positiva (~1,520 mUI/mL).',
                'text' => 'Útero en anteversión, de tamaño normal, SIN saco gestacional intrauterino identificable. Endometrio engrosado (12 mm), aspecto decidualizado. Ovario derecho con imagen anexial paraovárica de 12 mm, anular, de paredes ligeramente engrosadas. Mínimo líquido libre en fondo de saco de Douglas. Anejo izquierdo sin alteraciones.',
                'impresion' => 'Embarazo de localización incierta con β-hCG por encima de la zona discriminatoria y útero vacío; hallazgos sospechosos de embarazo ectópico. Se sugiere control seriado.',
                'cie' => ['JA01', 'XT0S', 'MD81'],
            ],
            [
                'days' => -30, 'mod' => 'US', 'like' => 'pélvico endovaginal', 'modality' => 'US Pélvico endovaginal', 'week' => 'Sem 5',
                'tecnica' => 'Ultrasonido pélvico endovaginal de control. β-hCG ~3,100 mUI/mL.',
                'text' => 'Persiste útero vacío sin saco gestacional intrauterino. En la trompa derecha se identifica el "signo del anillo tubárico": estructura anular ecogénica de 16 mm con saco gestacional extrauterino que contiene vesícula vitelina. Aumento del líquido libre pélvico de aspecto simple. Doppler con anillo de fuego periférico.',
                'impresion' => 'Embarazo ectópico tubárico derecho (saco extrauterino con vesícula vitelina). Líquido libre pélvico en aumento.',
                'cie' => ['JA01.1', 'MD81'],
            ],
            [
                'days' => -26, 'mod' => 'US', 'like' => 'obstétrico', 'modality' => 'US Obstétrico', 'week' => 'Sem 5+4',
                'tecnica' => 'Ultrasonido obstétrico/pélvico de control.',
                'text' => 'Masa anexial derecha de 22 mm que ahora contiene embrión con longitud céfalo-caudal de 4 mm y ACTIVIDAD CARDIACA extrauterina presente (~110 lpm). Útero vacío. Moderado líquido libre en Douglas y corredera parietocólica derecha, con ecos finos en suspensión sugestivos de hemoperitoneo incipiente.',
                'impresion' => 'Embarazo ectópico tubárico derecho VIABLE (latido extrauterino). Hemoperitoneo incipiente. Riesgo de rotura.',
                'cie' => ['JA01.1', 'DC51.2'],
            ],
            [
                'days' => -21, 'mod' => 'RM', 'like' => 'pelvis', 'modality' => 'RM Pelvis', 'week' => 'Sem 6',
                'tecnica' => 'Resonancia magnética de pelvis, secuencias T1, T2 y T1 con saturación grasa.',
                'text' => 'Masa anexial derecha heterogénea de 30 mm, con hematosalpinx (contenido hiperintenso en T1 por productos hemáticos) y realce de la pared tubárica. Útero sin gestación intracavitaria. Hemoperitoneo leve-moderado en fondo de saco. Ovarios con cuerpo lúteo derecho.',
                'impresion' => 'Embarazo ectópico tubárico derecho con hematosalpinx y hemoperitoneo leve-moderado.',
                'cie' => ['JA01.1', 'GA17.2', 'DC51.2'],
            ],
            [
                'days' => -17, 'mod' => 'RX', 'like' => 'abdomen de pie', 'modality' => 'Radiografía de abdomen', 'week' => 'Sem 6+3',
                'tecnica' => 'Radiografía simple de abdomen A.P. en bipedestación (estudio de abdomen agudo).',
                'text' => 'NO se observa neumoperitoneo (no hay aire libre subdiafragmático), lo que aleja la perforación de víscera hueca. Borramiento de la línea del psoas derecho y veladura difusa en hemiabdomen inferior con desplazamiento de asas, hallazgos indirectos de líquido libre intraperitoneal. Patrón aéreo intestinal inespecífico, sin niveles hidroaéreos patológicos.',
                'impresion' => 'Signos indirectos de líquido libre intraperitoneal SIN neumoperitoneo. Compatible con hemoperitoneo en el contexto clínico.',
                'cie' => ['DC51.2', 'MD81'],
            ],
            [
                'days' => -14, 'mod' => 'RM', 'like' => 'pelvis', 'modality' => 'RM Pelvis I y II', 'week' => 'Sem 6+5',
                'tecnica' => 'Resonancia magnética de pelvis con contraste (gadolinio), T1/T2/difusión.',
                'text' => 'Solución de continuidad de la pared tubárica derecha con material hemático extravasado: ROTURA tubárica. Hematoma anexial derecho de 45 mm. Hemoperitoneo moderado-severo que ocupa el fondo de saco y asciende por ambas correderas parietocólicas. Útero vacío.',
                'impresion' => 'Embarazo ectópico tubárico derecho ROTO, con hematoma anexial y hemoperitoneo moderado-severo. Urgencia quirúrgica.',
                'cie' => ['JA01.1', 'DC51.2'],
            ],
            [
                'days' => -10, 'mod' => 'RM', 'like' => 'abdomen superior', 'modality' => 'RM Abdomen superior', 'week' => 'Sem 7',
                'tecnica' => 'Resonancia magnética de abdomen superior para valorar extensión del hemoperitoneo.',
                'text' => 'Líquido libre con productos hemáticos que se extiende al espacio hepatorrenal (bolsa de Morrison) y al espacio subfrénico derecho. Hígado, bazo, páncreas y riñones SIN lesiones traumáticas ni focales que justifiquen el sangrado. El origen del hemoperitoneo es pélvico.',
                'impresion' => 'Hemoperitoneo de origen pélvico (embarazo ectópico roto) con extensión a espacio subfrénico. Sin lesión de órgano sólido abdominal.',
                'cie' => ['DC51.2', 'MG40'],
            ],
            [
                'days' => 0, 'mod' => 'RM', 'like' => 'pelvis', 'modality' => 'RM Pelvis', 'week' => 'Sem 7+2 (post-tratamiento)',
                'tecnica' => 'Resonancia magnética de pelvis de control posquirúrgico (salpingectomía derecha).',
                'text' => 'Cambios postquirúrgicos en anejo derecho por salpingectomía, sin masa anexial residual ni saco gestacional. Marcada disminución del hematoma previo (residual de 12 mm). Líquido libre en franca resolución, mínimo en fondo de saco. Útero y anejo izquierdo sin alteraciones.',
                'impresion' => 'Cambios postratamiento de embarazo ectópico tubárico derecho roto, con resolución del hemoperitoneo y sin enfermedad residual.',
                'cie' => ['JA01.1'],
            ],
        ];

        foreach ($studies as $s) {
            $date = Carbon::today()->addDays($s['days']);
            $typeId = $this->studyTypeId($s['mod'], $s['like']);
            if (! $typeId) {
                $this->command->warn("Tipo de estudio no encontrado: {$s['mod']} / {$s['like']}; se omite.");
                continue;
            }

            $study = Study::create([
                'patient_id' => $patient->id,
                'branch_id' => $branch->id,
                'payer_id' => \App\Models\Payer::first()?->id,
                'radiologist_id' => $doctor->id,
                'doctor_id' => null,
                'study_date' => $date,
                'status' => StudyStatus::APROBADO,
            ]);
            $study->studyTypes()->attach($typeId);

            Interpretation::create([
                'study_id' => $study->id,
                'study_type_id' => $typeId,
                'user_id' => $doctor->id,
                'tecnica' => $s['tecnica'],
                'text' => $s['text'],
                'impresion' => $s['impresion'],
                'diagnoses' => $this->dxList($s['cie']),
                'kind' => 'oficial',
                'is_current' => true,
                'version' => 1,
                'status' => 11,
                'approved_at' => $date,
                'approved_by' => $doctor->id,
            ]);
        }

        Setting::set('demo_ectopic_done', '1');
        $this->command->info("DemoEctopicPatientSeeder: paciente {$patient->full_name} con ".count($studies).' estudios.');
    }

    /** Resuelve el ID de un tipo de estudio por código de modalidad + nombre (el más corto que coincida). */
    private function studyTypeId(string $modCode, string $nameLike): ?int
    {
        return \App\Models\StudyType::whereHas('modality', fn ($q) => $q->where('code', $modCode))
            ->where('name', 'like', '%'.$nameLike.'%')
            ->orderByRaw('LENGTH(name) asc') // LENGTH: MySQL y SQLite
            ->value('id');
    }

    /** Construye la lista de diagnósticos (formato DiagnosisManager) a partir de códigos CIE-11. */
    private function dxList(array $codes): array
    {
        $out = [];
        foreach ($codes as $i => $code) {
            $m = MedicalCatalog::where('type', 'CIE11')->where('code', $code)->first();
            if (! $m) {
                continue;
            }
            $out[] = [
                'medical_catalog_id' => $m->id,
                'code' => $m->code,
                'description' => $m->description,
                'code_system' => 'icd11',
                'type' => 'CIE11',
                'is_primary' => $i === 0,
            ];
        }
        return $out;
    }
}

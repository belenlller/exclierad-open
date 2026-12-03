<?php

namespace Database\Seeders;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\Interpretation;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use Database\Seeders\Concerns\DemoReportTexts;
use Database\Seeders\Concerns\SkipsWhenClinicLive;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * La ciudad ficticia de la red de demostración (`ciudad-conectada.json`): las MISMAS personas (mismas
 * CURP), médicos y estudios de imagen en cada centro, para que Exclie EMR las encuentre por CURP en
 * cualquier nodo. Todo es inventado; la CURP cumple estructura y dígito verificador y la «verificación»
 * con RENAPO es simulada (se marca `curp_verified_at`).
 *
 * Si hay manifiesto del Orthanc de demo (`demo.ciudad_manifest`), cada estudio queda ligado a su
 * StudyInstanceUID re-etiquetado (imágenes públicas con licencia, ver créditos en «Acerca de este
 * demo»). Un estudio cuya modalidad no ofrece el centro (p. ej. un centro dental sin mastografía) no se
 * siembra: el paciente sí.
 *
 * Con `demo.ciudad_asignacion` cada estudio queda solo en el centro donde se hizo (las personas siguen en todos).
 * Corre AL FINAL de DatabaseSeeder: los seeders al azar (agenda, caja, lista de trabajo) no deben colgarles
 * estudios inventados a las personas de la ciudad.
 *
 * Idempotente por CURP / número de acceso. Solo corre en demo (nunca con la base en vivo).
 */
class CiudadConectadaSeeder extends Seeder
{
    use SkipsWhenClinicLive;

    /** Modalidad DICOM → códigos de modalidad del catálogo de los paquetes. */
    private const MODALIDADES = [
        'MG' => ['MG'], 'CT' => ['TC', 'CT'], 'US' => ['US'], 'CR' => ['RX', 'CR', 'DX'], 'DX' => ['RX', 'DX'], 'MR' => ['RM', 'MR'],
    ];

    /** Palabras para escoger el tipo de estudio del catálogo del centro. */
    private const PALABRAS = [
        'MG' => ['mastograf'], 'CT' => ['cráneo', 'craneo', 'cabeza'], 'MR' => ['rodilla'],
        'CR' => ['tórax', 'torax'], 'US' => ['obst', 'tiroid', 'pélv', 'pelv'],
    ];

    /** Fechas fijas (coinciden con el StudyDate de los DICOM re-etiquetados). */
    private const FECHAS = [
        'pac-01' => '2026-10-20 09:10', 'pac-03' => '2026-10-31 23:40', 'pac-04' => '2026-10-27 10:30',
        'pac-05' => '2026-10-22 12:15', 'pac-06' => '2026-10-15 17:20', 'pac-07' => '2026-10-26 08:45',
        'pac-08' => '2026-10-29 07:50',
    ];

    /** Pendientes de interpretar (para recorrer lista de trabajo e interpretación en vivo). */
    private const PENDIENTES = ['pac-04', 'pac-08'];

    /** Hallazgos ficticios para las interpretaciones aprobadas. */
    private const HALLAZGOS = [
        'MG' => ['Mamas de patrón fibroglandular disperso (ACR B). Sin masas, distorsiones ni microcalcificaciones sospechosas.', 'BI-RADS 1: estudio negativo. Control anual.'],
        'CT' => ['Parénquima cerebral de densidad normal. Sin colecciones intra ni extraaxiales. Línea media centrada. Calota íntegra.', 'Tomografía de cráneo sin hallazgos agudos.'],
        'CR' => ['Campos pulmonares bien ventilados, sin consolidaciones. Silueta cardiaca de tamaño normal. Senos costodiafragmáticos libres.', 'Radiografía de tórax sin alteraciones.'],
        'MR' => ['Señal heterogénea en menisco medial, cuerno posterior, sin extensión a la superficie articular. Ligamentos cruzados íntegros. Derrame articular escaso.', 'Cambios degenerativos del menisco medial. Sin rotura evidente.'],
        'US' => ['Glándula tiroides de forma y tamaño normales, ecotextura discretamente heterogénea. Sin nódulos. Vascularidad conservada.', 'Ecotextura sugestiva de tiroiditis crónica. Correlacionar con perfil tiroideo.'],
    ];

    public function run(): void
    {
        if ($this->skipWhenClinicLive()) {
            return;
        }
        $ciudad = $this->readJson((string) config('demo.ciudad_json'));
        if ($ciudad === null) {
            $this->command?->warn('CiudadConectadaSeeder: sin DEMO_CIUDAD_JSON; no se siembra la ciudad ficticia.');

            return;
        }
        $manifiesto = collect($this->readJson((string) config('demo.ciudad_manifest')) ?? [])->keyBy('paciente');

        $branch = Branch::query()->orderBy('id')->first();
        $payer = Payer::query()->where('name', 'Público en General')->first() ?? Payer::query()->orderBy('id')->first();
        $radiologo = User::query()->where('is_demo', true)->where('role', UserRole::MEDICO)->first();
        $tecnico = User::query()->where('is_demo', true)->where('role', UserRole::TECNICO)->first();
        if ($branch === null || $payer === null) {
            $this->command?->warn('CiudadConectadaSeeder: faltan unidad o convenio; corre primero el catálogo.');

            return;
        }

        // El radiólogo demo firma como el radiólogo ficticio de la ciudad (med-07).
        $medicos = collect($ciudad['medicos'] ?? [])->keyBy('id');
        if ($radiologo !== null && ($rad = $medicos->get('med-07'))) {
            $radiologo->forceFill(['name' => $rad['nombre'], 'professional_id' => $rad['cedula']])->saveQuietly();
            $this->firmaFicticia($radiologo);
        }

        $doctores = [];
        foreach ($medicos as $id => $m) {
            if (in_array($id, ['med-07', 'med-08'], true)) {
                continue; // radiólogo (usuario) y responsable de laboratorio (otro sistema)
            }
            $doctores[$id] = Doctor::query()->firstOrCreate(
                ['professional_id' => $m['cedula']],
                ['name' => $m['nombre'], 'specialty' => $m['especialidad'], 'active' => true],
            );
        }

        $pacientes = [];
        foreach ($ciudad['pacientes'] ?? [] as $p) {
            $patient = Patient::query()->firstOrNew(['curp' => $p['curp']]);
            $patient->fill([
                // Mismo formato que el resto de los expedientes del demo (no en mayúsculas).
                'first_name' => $p['nombre'],
                'paternal_last_name' => $p['apellido_paterno'],
                'maternal_last_name' => $p['apellido_materno'],
                'gender' => $p['sexo'] === 'F' ? 'Femenino' : 'Masculino',
                'birth_date' => $p['fecha_nacimiento'],
                'municipality' => 'CHIHUAHUA',
                'state' => 'CHIHUAHUA',
                'phone_primary' => '6140000'.substr(preg_replace('/\D/', '', $p['id']).'000', 0, 3),
                'occupation' => 'Paciente ficticio de la red de demostración',
            ]);
            $patient->curp_verified_at ??= Carbon::parse('2026-10-01 09:00'); // RENAPO simulado
            $patient->save();
            $pacientes[$p['id']] = $patient;
        }

        $tipos = StudyType::query()->with('modality')->where('active', true)->get();
        $asignacion = self::asignacion((string) config('demo.ciudad_asignacion'));
        $centro = (string) config('demo.slug');
        $n = 0;
        foreach ($ciudad['estudios_imagen'] ?? [] as $i => $e) {
            if (! self::tocaAqui($asignacion, $e['paciente'], $centro)) {
                continue; // el estudio se hizo en otro centro de la red
            }
            $patient = $pacientes[$e['paciente']] ?? null;
            $tipo = $this->tipoPara($tipos, $e['modalidad'], $e['estudio']);
            if ($patient === null || $tipo === null) {
                continue;
            }
            $dicom = $manifiesto->get($e['paciente']);
            $fecha = Carbon::parse(self::FECHAS[$e['paciente']] ?? 'now', config('app.timezone'));
            $pendiente = in_array($e['paciente'], self::PENDIENTES, true);

            $study = Study::query()->firstOrNew(['patient_id' => $patient->id, 'pacs_study_uid' => $dicom['study_instance_uid'] ?? null, 'study_date' => $fecha]);
            $study->fill([
                'branch_id' => $branch->id,
                'payer_id' => $payer->id,
                'doctor_id' => ($e['medico_solicitante'] ?? null) ? ($doctores[$e['medico_solicitante']]->id ?? null) : null,
                'technician_id' => $tecnico?->id,
                'radiologist_id' => $radiologo?->id,
                'study_date' => $fecha,
                'status' => $pendiente ? StudyStatus::EN_PROCESO : StudyStatus::PARA_ENTREGA,
            ]);
            $study->created_at = $fecha;
            $study->updated_at = $fecha;
            $study->save();
            $study->studyTypes()->syncWithoutDetaching([$tipo->id]);

            if (! $pendiente && $radiologo !== null && ! Interpretation::query()->where('study_id', $study->id)->exists()) {
                [$hallazgos, $impresion] = self::HALLAZGOS[$e['modalidad']] ?? self::HALLAZGOS['CR'];
                Interpretation::create([
                    'study_id' => $study->id,
                    'study_type_id' => $tipo->id,
                    'user_id' => $radiologo->id,
                    'tecnica' => DemoReportTexts::for($tipo->modality?->code, $tipo->name)['tecnica'],
                    'text' => $hallazgos,
                    'impresion' => $impresion,
                    'is_current' => true,
                    'version' => 1,
                    'status' => 11,
                    'approved_at' => (clone $fecha)->addHours(6),
                    'approved_by' => $radiologo->id,
                ]);
            }
            $n++;
        }

        Setting::set('demo_ciudad_done', '1');
        $this->command?->info(sprintf('CiudadConectadaSeeder: %d personas, %d médicos, %d estudios de imagen (%d con DICOM).',
            count($pacientes), count($doctores), $n, $manifiesto->count()));
    }

    /**
     * Firma digitalizada FICTICIA (un trazo dibujado, no la de nadie) para que el PDF del radiólogo demo no salga
     * con la firma en blanco. Se guarda en el disco privado como cualquier firma (App\Support\UserSignature).
     */
    private function firmaFicticia(User $user): void
    {
        if (\App\Support\UserSignature::exists($user) || ! function_exists('imagecreatetruecolor')) {
            return;
        }
        $img = imagecreatetruecolor(600, 180);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 255, 255, 255, 127));
        $tinta = imagecolorallocate($img, 20, 40, 110);
        imagesetthickness($img, 4);
        $prev = null;
        for ($x = 30; $x <= 520; $x += 3) {
            $y = (int) (95 + 34 * sin($x / 19) * cos($x / 53) + 14 * sin($x / 6.1) - ($x - 30) * 0.06);
            if ($prev) {
                imageline($img, $prev[0], $prev[1], $x, $y, $tinta);
            }
            $prev = [$x, $y];
        }
        imagesetthickness($img, 3);
        imageline($img, 60, 150, 560, 138, $tinta); // rúbrica
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        imagedestroy($img);
        $path = 'signatures/u'.$user->id.'-demo-'.Str::random(12).'.png';
        \Illuminate\Support\Facades\Storage::disk(\App\Support\UserSignature::DISK)->put($path, $png);
        $user->forceFill(['signature_path' => $path])->saveQuietly();
    }

    /** «pac-01=centro-norte,*=rad» → ['pac-01' => 'centro-norte', '*' => 'rad']. */
    public static function asignacion(string $texto): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $texto))) as $par) {
            [$k, $v] = array_pad(array_map('trim', explode('=', $par, 2)), 2, '');
            if ($k !== '' && $v !== '') {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /** Sin asignación: el estudio va en todos los centros. Con asignación: solo en el suyo o en el centro «*». */
    public static function tocaAqui(array $asignacion, string $paciente, string $centro): bool
    {
        if ($asignacion === []) {
            return true;
        }

        return ($asignacion['*'] ?? null) === $centro || ($asignacion[$paciente] ?? null) === $centro;
    }

    private function tipoPara($tipos, string $modalidad, string $estudio): ?StudyType
    {
        $codigos = self::MODALIDADES[$modalidad] ?? [$modalidad];
        $deModalidad = $tipos->filter(fn ($t) => in_array(strtoupper((string) $t->modality?->code), $codigos, true));
        if ($deModalidad->isEmpty()) {
            return null;
        }
        $estudioL = Str::lower($estudio);
        foreach (self::PALABRAS[$modalidad] ?? [] as $palabra) {
            if (! str_contains($estudioL, $palabra) && $modalidad === 'US') {
                continue; // en US la palabra tiene que estar en el nombre del estudio de la ciudad
            }
            $hit = $deModalidad->first(fn ($t) => str_contains(Str::lower($t->name), $palabra));
            if ($hit) {
                return $hit;
            }
        }

        return $deModalidad->first();
    }

    private function readJson(string $path): ?array
    {
        if ($path === '' || ! is_file($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : null;
    }
}

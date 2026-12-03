<?php

namespace Database\Seeders;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Http\Controllers\BiopsyController;
use App\Http\Controllers\ProcedureClinicalController;
use App\Models\BiopsyProcedure;
use App\Models\BiopsySpecimen;
use App\Models\Branch;
use App\Models\ClinicalNote;
use App\Models\ConsentForm;
use App\Models\Doctor;
use App\Models\Material;
use App\Models\MaterialStock;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\PathologyLab;
use App\Models\PathologyResult;
use App\Models\PathologyShipment;
use App\Models\Payer;
use App\Models\PriceList;
use App\Models\RadpathCorrelation;
use App\Models\Study;
use App\Models\StudyCost;
use App\Models\StudyMaterialConsumption;
use App\Models\StudyType;
use App\Models\SurgicalChecklist;
use App\Models\User;
use App\Services\BiopsyStudySync;
use App\Services\DocumentSealService;
use App\Services\SealVerifier;
use Database\Seeders\Concerns\SkipsWhenClinicLive;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Biopsias de DEMOSTRACIÓN, 100 % ficticias:
 *
 *  1. Catálogo: tipos intervencionistas por guía (US, mastografía/estereotaxia, TC) con precio por
 *     convenio, insumos con su BOM, laboratorios de patología y la plantilla del consentimiento.
 *  2. Ocho casos en etapas distintas: agendada, preprocedimiento, en patología, muestra «perdida»
 *     (más de 10 días sin resultado), concordante cerrada, discordante con rebiopsia pendiente,
 *     seguimiento vencido y resultado por correlacionar.
 *
 * Idempotente POR LÍNEA: catálogo con firstOrCreate (no pisa lo capturado) y cada caso marcado en
 * `studies.notes`; si el caso ya existe no se vuelve a sembrar. No usa Faker (prod corre --no-dev).
 * Con la base en vivo (`clinic_live`) no siembra nada. Debe correr DESPUÉS de los seeders de
 * historia (DemoDataSeeder/DemoFillSeeder) para que sus estudios al azar no tomen tipos de biopsia.
 */
class BiopsyDemoSeeder extends Seeder
{
    use SkipsWhenClinicLive;

    private const MARKER = 'Caso de demostración de biopsias #';

    /** Tipos intervencionistas por modalidad (código) → precio s/IVA de Público en General. */
    public const STUDY_TYPES = [
        'US' => [
            'BAAF de tiroides guiada por ultrasonido' => 2500,
            'BAAF de ganglio linfático guiada por ultrasonido' => 2500,
            'Biopsia con aguja gruesa de mama guiada por ultrasonido' => 3800,
            'Biopsia de mama asistida por vacío guiada por ultrasonido' => 9500,
        ],
        'MG' => [
            'Biopsia estereotáctica de mama' => 7500,
        ],
        'TC' => [
            'Biopsia de pulmón guiada por tomografía' => 8500,
            'Biopsia hepática guiada por tomografía' => 8000,
            'Biopsia ósea guiada por tomografía' => 8500,
        ],
    ];

    public const LABS = [
        ['name' => 'Laboratorio de Patología Demo Norte', 'contact_name' => 'Recepción de muestras', 'phone' => '55 0000 1001', 'email' => 'muestras@patologia-norte.test', 'turnaround_days' => 7],
        ['name' => 'Patología Diagnóstica Ejemplo', 'contact_name' => 'Recepción de muestras', 'phone' => '55 0000 1002', 'email' => 'recepcion@patologia-ejemplo.test', 'turnaround_days' => 10],
        ['name' => 'Citopatología Demo Sur', 'contact_name' => 'Recepción de muestras', 'phone' => '55 0000 1003', 'email' => 'citologia@demo-sur.test', 'turnaround_days' => 5],
    ];

    /** Insumos: nombre → [unidad, costo]. */
    public const MATERIALS = [
        'Aguja hipodérmica 22G para BAAF' => ['pza', 18],
        'Aguja de biopsia trucut 14G' => ['pza', 420],
        'Aguja de biopsia trucut 18G' => ['pza', 390],
        'Aguja coaxial 17G' => ['pza', 350],
        'Aguja de biopsia asistida por vacío 10G' => ['pza', 2400],
        'Aguja de biopsia ósea 11G' => ['pza', 950],
        'Frasco con formol al 10 % (60 ml)' => ['pza', 25],
        'Laminilla portaobjetos' => ['pza', 3],
        'Lidocaína al 2 % (ámpula 5 ml)' => ['ámpula', 22],
        'Clip marcador de sitio de biopsia' => ['pza', 1100],
        'Gasa estéril 10 x 10 cm' => ['sobre', 6],
    ];

    /** BOM por tipo: tipo → [insumo => cantidad]. */
    public const BOM = [
        'BAAF de tiroides guiada por ultrasonido' => ['Aguja hipodérmica 22G para BAAF' => 2, 'Laminilla portaobjetos' => 4, 'Lidocaína al 2 % (ámpula 5 ml)' => 1, 'Gasa estéril 10 x 10 cm' => 2],
        'BAAF de ganglio linfático guiada por ultrasonido' => ['Aguja hipodérmica 22G para BAAF' => 2, 'Laminilla portaobjetos' => 4, 'Lidocaína al 2 % (ámpula 5 ml)' => 1, 'Gasa estéril 10 x 10 cm' => 2],
        'Biopsia con aguja gruesa de mama guiada por ultrasonido' => ['Aguja de biopsia trucut 14G' => 1, 'Frasco con formol al 10 % (60 ml)' => 1, 'Lidocaína al 2 % (ámpula 5 ml)' => 1, 'Clip marcador de sitio de biopsia' => 1, 'Gasa estéril 10 x 10 cm' => 2],
        'Biopsia de mama asistida por vacío guiada por ultrasonido' => ['Aguja de biopsia asistida por vacío 10G' => 1, 'Frasco con formol al 10 % (60 ml)' => 1, 'Lidocaína al 2 % (ámpula 5 ml)' => 2, 'Clip marcador de sitio de biopsia' => 1, 'Gasa estéril 10 x 10 cm' => 3],
        'Biopsia estereotáctica de mama' => ['Aguja de biopsia asistida por vacío 10G' => 1, 'Frasco con formol al 10 % (60 ml)' => 1, 'Lidocaína al 2 % (ámpula 5 ml)' => 2, 'Clip marcador de sitio de biopsia' => 1, 'Gasa estéril 10 x 10 cm' => 3],
        'Biopsia de pulmón guiada por tomografía' => ['Aguja coaxial 17G' => 1, 'Aguja de biopsia trucut 18G' => 1, 'Frasco con formol al 10 % (60 ml)' => 1, 'Lidocaína al 2 % (ámpula 5 ml)' => 1, 'Gasa estéril 10 x 10 cm' => 2],
        'Biopsia hepática guiada por tomografía' => ['Aguja coaxial 17G' => 1, 'Aguja de biopsia trucut 18G' => 1, 'Frasco con formol al 10 % (60 ml)' => 2, 'Lidocaína al 2 % (ámpula 5 ml)' => 1, 'Gasa estéril 10 x 10 cm' => 2],
        'Biopsia ósea guiada por tomografía' => ['Aguja de biopsia ósea 11G' => 1, 'Frasco con formol al 10 % (60 ml)' => 1, 'Lidocaína al 2 % (ámpula 5 ml)' => 2, 'Gasa estéril 10 x 10 cm' => 2],
    ];

    public function run(): void
    {
        if ($this->skipWhenClinicLive()) {
            return;
        }
        // Dos contenedores del mismo deploy no siembran los casos a la vez (idempotencia por caso + candado).
        if (! $this->claimSeedLock('biopsy_demo')) {
            return;
        }

        $types = $this->seedCatalog();
        BiopsyController::consentTemplate();

        $radiologo = User::where('is_demo', true)->where('role', UserRole::MEDICO)->first()
            ?? User::where('role', UserRole::MEDICO)->first();
        $recepcion = User::where('is_demo', true)->where('role', UserRole::RECEPCION)->first() ?? $radiologo;
        $branch = Branch::where('name', 'Sucursal Centro')->first() ?? Branch::orderBy('id')->first();
        $payer = Payer::where('name', 'Público en General')->first() ?? Payer::orderBy('id')->first();
        if (! $radiologo || ! $branch || ! $payer) {
            $this->command?->warn('BiopsyDemoSeeder: faltan radiólogo, unidad o convenio; solo se sembró el catálogo.');

            return;
        }

        $labs = PathologyLab::orderBy('id')->get()->values();
        $created = 0;
        // Los sellos (DocumentSealService) registran al radiólogo que firma. Se suelta al terminar:
        // en pruebas la misma app sirve después peticiones que no deben heredar esta sesión.
        Auth::setUser($radiologo);
        try {
            foreach ($this->cases() as $key => $case) {
                if (Study::where('notes', self::MARKER.$key)->exists()) {
                    continue;
                }
                DB::transaction(fn () => $this->seedCase($key, $case, $types, $labs, $branch, $payer, $radiologo, $recepcion));
                $created++;
            }
        } finally {
            Auth::forgetUser();
        }

        // Estado del estudio alineado con la etapa (misma regla que la pantalla, solo transiciones
        // del enum). También corrige casos sembrados antes de esta regla; sin cambios, no escribe nada.
        $sync = app(BiopsyStudySync::class);
        foreach (Study::where('notes', 'like', self::MARKER.'%')->with('biopsyProcedure')->get() as $study) {
            if ($study->biopsyProcedure) {
                $sync->sync($study->biopsyProcedure);
            }
        }

        $this->command?->info("BiopsyDemoSeeder: catálogo listo, {$created} casos nuevos.");
    }

    /** Catálogo idempotente. Devuelve [nombre del tipo => StudyType]. */
    private function seedCatalog(): array
    {
        foreach (self::LABS as $lab) {
            PathologyLab::firstOrCreate(['name' => $lab['name']], [...$lab, 'active' => true]);
        }

        $branch = Branch::where('name', 'Sucursal Centro')->first() ?? Branch::orderBy('id')->first();
        $materials = [];
        foreach (self::MATERIALS as $name => [$unit, $cost]) {
            $materials[$name] = Material::firstOrCreate(['name' => $name], [
                'measure_unit' => $unit, 'presentation' => $unit, 'cost' => $cost, 'min_quantity' => 5, 'active' => true,
            ]);
            if ($branch) {
                MaterialStock::firstOrCreate(['material_id' => $materials[$name]->id, 'branch_id' => $branch->id], ['quantity' => 40]);
            }
        }

        $payers = Payer::all();
        $types = [];
        foreach (self::STUDY_TYPES as $code => $list) {
            $modality = Modality::firstOrCreate(['code' => $code], ['name' => DemoCatalogSeeder::MODALITIES[$code] ?? $code]);
            foreach ($list as $name => $basePrice) {
                $type = StudyType::firstOrCreate(
                    ['name' => $name, 'modality_id' => $modality->id],
                    ['is_interpretable' => false, 'is_interventional' => true, 'active' => true],
                );
                foreach ($payers as $p) {
                    $factor = DemoCatalogSeeder::PAYERS[$p->name] ?? 1.0;
                    PriceList::firstOrCreate(
                        ['study_type_id' => $type->id, 'payer_id' => $p->id],
                        ['price' => round($basePrice * $factor / 10) * 10],
                    );
                }
                if (! $type->materials()->exists()) {
                    $type->materials()->sync(collect(self::BOM[$name] ?? [])
                        ->mapWithKeys(fn ($qty, $mat) => [$materials[$mat]->id => ['quantity' => $qty]])->all());
                }
                $types[$name] = $type;
            }
        }

        return $types;
    }

    private function seedCase(int $key, array $c, array $types, $labs, Branch $branch, Payer $payer, User $radiologo, User $recepcion): void
    {
        $now = Carbon::now();
        $date = $c['day'] >= 0 ? $now->copy()->addDays($c['day'])->setTime(9, 30) : $now->copy()->subDays(-$c['day'])->setTime(10, 0);
        $type = $types[$c['type']];

        $patient = Patient::create([
            ...$c['patient'],
            'municipality' => brand('default_municipality') ?: 'NO ESPECIFICADO',
            'state' => brand('default_state') ?: 'NO ESPECIFICADO',
            'phone_primary' => '55'.str_pad((string) (40000000 + $key * 1111), 8, '0', STR_PAD_LEFT),
        ]);

        $study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => $payer->id,
            'doctor_id' => Doctor::orderBy('id')->value('id'),
            'radiologist_id' => $radiologo->id,
            'study_date' => $date,
            'status' => $c['status'],
            'notes' => self::MARKER.$key,
        ]);
        $study->studyTypes()->attach($type->id);
        $price = (float) (PriceList::where('study_type_id', $type->id)->where('payer_id', $payer->id)->value('price') ?? 0);
        StudyCost::create([
            'study_id' => $study->id, 'study_type_id' => $type->id, 'price' => $price,
            'doctor_fee' => round($price * 0.20, 2), 'technician_fee' => 0, 'material_cost' => 0,
        ]);

        if (empty($c['pre'])) {
            return; // agendada: el caso aún no se abre
        }

        $p = BiopsyProcedure::openFor($study);
        $p->update([...$c['pre'], 'preprocedure_by' => $radiologo->id, 'preprocedure_at' => $date->copy()->subMinutes(40)]);

        $consent = ConsentForm::create([
            'patient_id' => $patient->id, 'study_id' => $study->id, 'created_by' => $recepcion->id,
            'type' => BiopsyProcedure::CONSENT_TYPE,
            'content' => 'Consentimiento informado para '.$type->name.' (demostración).',
        ]);
        if (empty($c['performed'])) {
            return; // preprocedimiento: consentimiento pendiente de firma
        }
        $consent->update(['signed_at' => $date->copy()->subMinutes(30), 'witness' => 'Familiar acompañante']);

        // Pausa de seguridad completa (formato de SurgicalChecklist::time_out).
        $at = $date->copy()->subMinutes(10)->toIso8601String();
        SurgicalChecklist::create([
            'study_id' => $study->id,
            'time_out' => collect(SurgicalChecklist::BIOPSY_TIME_OUT)->map(fn () => ['done' => true, 'by' => $radiologo->name, 'at' => $at])->all(),
            'completed_at' => $date->copy()->subMinutes(10),
        ]);

        foreach ($c['specimens'] as $i => $sp) {
            BiopsySpecimen::create([
                ...$sp,
                'biopsy_procedure_id' => $p->id,
                'sequence' => $i + 1,
                'code' => "{$p->folio}-".($i + 1),
                'laterality' => $p->laterality,
                'collected_by' => $radiologo->id,
                'collected_at' => $date,
            ]);
        }
        $p->update(['performed_by' => $radiologo->id, 'performed_at' => $date]);

        foreach ($type->materials as $m) {
            StudyMaterialConsumption::create(['study_id' => $study->id, 'material_id' => $m->id, 'quantity' => $m->pivot->quantity, 'recorded_by' => $radiologo->id]);
        }

        $this->seedNote($study, $p, $c['note'], $type, $radiologo, $date);

        if (empty($c['shipment'])) {
            return;
        }
        $sent = $now->copy()->subDays($c['shipment']['days'])->setTime(13, 0);
        $shipment = PathologyShipment::create([
            'biopsy_procedure_id' => $p->id,
            'pathology_lab_id' => $labs[$c['shipment']['lab']]->id,
            'folio' => BiopsyProcedure::nextFolio(PathologyShipment::class, 'ENV'),
            'sent_at' => $sent,
            'sent_by' => $recepcion->id,
            'courier' => 'Mensajería interna',
            'received_at' => $c['shipment']['received'] ? $sent->copy()->addHours(20) : null,
            'received_by_name' => $c['shipment']['received'] ? 'Recepción de muestras del laboratorio' : null,
            'reception_registered_by' => $c['shipment']['received'] ? $recepcion->id : null,
        ]);
        BiopsySpecimen::where('biopsy_procedure_id', $p->id)->update(['pathology_shipment_id' => $shipment->id]);

        if (empty($c['result'])) {
            return;
        }
        $result = PathologyResult::create([
            ...$c['result']['data'],
            'biopsy_procedure_id' => $p->id,
            'pathology_shipment_id' => $shipment->id,
            'reported_on' => $now->copy()->subDays($c['result']['reported'])->toDateString(),
            'received_at' => $now->copy()->subDays($c['result']['received'])->setTime(11, 0),
            'recorded_by' => $recepcion->id,
            'is_current' => true,
            'version' => 1,
        ]);

        if (empty($c['correlation'])) {
            return;
        }
        $signed = $now->copy()->subDays($c['correlation']['signed'])->setTime(16, 0);
        $correlation = RadpathCorrelation::create([
            ...$c['correlation']['data'],
            'biopsy_procedure_id' => $p->id,
            'pathology_result_id' => $result->id,
            'follow_up_due_on' => $c['correlation']['due'] === null ? null : $signed->copy()->addDays($c['correlation']['due'])->toDateString(),
            'signed_by' => $radiologo->id,
            'signed_at' => $signed,
            'is_current' => true,
            'version' => 1,
        ]);
        app(DocumentSealService::class)->seal($correlation, app(SealVerifier::class)->payloadFor($correlation));

        if (isset($c['notified'])) {
            $p->update(['patient_notified_at' => $now->copy()->subDays($c['notified'])->setTime(12, 0), 'notified_by' => $recepcion->id, 'notification_channel' => $c['channel'] ?? 'telefono']);
        }
        if (isset($c['done'])) {
            $p->update(['recommendation_done_at' => $now->copy()->subDays($c['done']['days']), 'recommendation_done_by' => $recepcion->id, 'recommendation_note' => $c['done']['note']]);
        }
    }

    /** Nota NOM-004 finalizada y sellada, compuesta con el mismo motor que la pantalla. */
    private function seedNote(Study $study, BiopsyProcedure $p, array $fields, StudyType $type, User $radiologo, Carbon $date): void
    {
        $structured = [
            ...$fields,
            'operador' => $radiologo->name,
            'insumos' => $type->materials->map(fn ($m) => (float) $m->pivot->quantity.' '.$m->measure_unit.' · '.$m->name)->implode("\n"),
        ];
        $note = ClinicalNote::create([
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'user_id' => $radiologo->id,
            'type' => BiopsyProcedure::NOTE_TYPE,
            'content' => ProcedureClinicalController::composeNoteContent(BiopsyProcedure::NOTE_TYPE, $structured),
            'structured' => $structured,
            'note_group' => (string) Str::uuid(),
            'is_current' => true,
            'version' => 1,
            'finalized_at' => $date->copy()->addMinutes(30),
            'approved_by' => $radiologo->id,
        ]);
        app(DocumentSealService::class)->seal($note, app(SealVerifier::class)->payloadFor($note));
    }

    /** Los ocho casos (fechas relativas a hoy). Pacientes ficticios. */
    private function cases(): array
    {
        $thyroidNote = ['guia' => 'US', 'tecnica' => 'Asepsia y antisepsia, anestesia local. Punción con aguja 22G con técnica de capilaridad bajo visión ecográfica continua.', 'aguja' => 'Hipodérmica 22G', 'pases' => 3, 'hallazgos' => 'Material hemático con grumos; extendidos fijados en alcohol.', 'complicaciones' => 'Ninguna', 'indicaciones' => 'Compresión local 10 minutos. Analgésico si hay dolor.'];
        $breastNote = ['guia' => 'US', 'tecnica' => 'Anestesia local con lidocaína al 2 %. Abordaje lateral con aguja trucut 14G bajo guía ecográfica; colocación de clip marcador.', 'aguja' => 'Trucut 14G', 'pases' => 4, 'hallazgos' => 'Cilindros blanquecinos que se hunden en formol.', 'complicaciones' => 'Ninguna', 'indicaciones' => 'Hielo local, vendaje compresivo 24 h. Datos de alarma explicados.'];

        return [
            1 => [
                'patient' => ['first_name' => 'Rosa Elena', 'paternal_last_name' => 'Ibarra', 'maternal_last_name' => 'Soto', 'gender' => 'Femenino', 'birth_date' => '1971-03-14'],
                'type' => 'BAAF de tiroides guiada por ultrasonido', 'day' => 1, 'status' => StudyStatus::AGENDADO,
            ],
            2 => [
                'patient' => ['first_name' => 'Martha Lucía', 'paternal_last_name' => 'Paredes', 'maternal_last_name' => 'Gil', 'gender' => 'Femenino', 'birth_date' => '1968-07-02'],
                'type' => 'Biopsia con aguja gruesa de mama guiada por ultrasonido', 'day' => 0, 'status' => StudyStatus::EN_PROCESO,
                'pre' => ['indication' => 'Nódulo sólido irregular de 14 mm en mama izquierda.', 'target_organ' => 'mama', 'target_site' => 'Radio 2, a 3 cm del pezón', 'laterality' => 'izquierda', 'prior_classification_system' => 'BI-RADS', 'prior_classification' => '4B', 'anticoagulant_status' => 'ninguno'],
            ],
            3 => [
                'patient' => ['first_name' => 'Jorge Alberto', 'paternal_last_name' => 'Fuentes', 'maternal_last_name' => 'Lara', 'gender' => 'Masculino', 'birth_date' => '1957-11-20'],
                'type' => 'Biopsia de pulmón guiada por tomografía', 'day' => -4, 'status' => StudyStatus::EN_PROCESO, 'performed' => true,
                'pre' => ['indication' => 'Nódulo pulmonar espiculado de 22 mm, crecimiento en control.', 'target_organ' => 'pulmon', 'target_site' => 'Segmento apical del lóbulo superior', 'laterality' => 'derecha', 'anticoagulant_status' => 'suspendido', 'anticoagulant_detail' => 'Clopidogrel suspendido 7 días antes'],
                'specimens' => [['fixative' => 'formol_10', 'site' => 'Nódulo LSD', 'cores' => 2], ['fixative' => 'formol_10', 'site' => 'Nódulo LSD, borde', 'cores' => 1]],
                'note' => ['guia' => 'TC', 'tecnica' => 'Decúbito prono. Abordaje posterior con sistema coaxial 17G y aguja trucut 18G bajo control tomográfico.', 'aguja' => 'Coaxial 17G / trucut 18G', 'pases' => 3, 'hallazgos' => 'Tres cilindros adecuados. Control final sin neumotórax.', 'complicaciones' => 'Ninguna', 'indicaciones' => 'Reposo 4 horas y radiografía de tórax de control.'],
                'shipment' => ['days' => 4, 'lab' => 0, 'received' => true],
            ],
            4 => [
                'patient' => ['first_name' => 'Héctor Manuel', 'paternal_last_name' => 'Ríos', 'maternal_last_name' => 'Cano', 'gender' => 'Masculino', 'birth_date' => '1979-05-09'],
                'type' => 'BAAF de ganglio linfático guiada por ultrasonido', 'day' => -16, 'status' => StudyStatus::EN_PROCESO, 'performed' => true,
                'pre' => ['indication' => 'Adenopatía cervical persistente de 18 mm sin hilio graso.', 'target_organ' => 'ganglio', 'target_site' => 'Ganglio cervical nivel IV', 'laterality' => 'izquierda', 'anticoagulant_status' => 'ninguno'],
                'specimens' => [['fixative' => 'alcohol', 'site' => 'Ganglio nivel IV'], ['fixative' => 'alcohol', 'site' => 'Ganglio nivel IV'], ['fixative' => 'citologia_liquida', 'site' => 'Ganglio nivel IV, lavado de aguja']],
                'note' => [...$thyroidNote, 'hallazgos' => 'Material blanquecino escaso; dos extendidos y lavado en medio líquido.'],
                'shipment' => ['days' => 15, 'lab' => 1, 'received' => false],
            ],
            5 => [
                'patient' => ['first_name' => 'Ana Sofía', 'paternal_last_name' => 'Treviño', 'maternal_last_name' => 'Luna', 'gender' => 'Femenino', 'birth_date' => '1962-01-28'],
                'type' => 'Biopsia estereotáctica de mama', 'day' => -42, 'status' => StudyStatus::ENTREGADO, 'performed' => true,
                'pre' => ['indication' => 'Microcalcificaciones pleomórficas agrupadas en cuadrante superior externo.', 'target_organ' => 'mama', 'target_site' => 'Cuadrante superior externo', 'laterality' => 'derecha', 'prior_classification_system' => 'BI-RADS', 'prior_classification' => '4C', 'anticoagulant_status' => 'ninguno'],
                'specimens' => [['fixative' => 'formol_10', 'site' => 'Microcalcificaciones CSE', 'cores' => 6, 'description' => 'Radiografía de cilindros con calcificaciones']],
                'note' => ['guia' => 'ESTEREOTAXIA', 'tecnica' => 'Mesa de estereotaxia en decúbito prono. Biopsia asistida por vacío 10G; clip marcador.', 'aguja' => 'Vacío 10G', 'pases' => 6, 'hallazgos' => 'Calcificaciones presentes en la radiografía de los cilindros.', 'complicaciones' => 'Ninguna', 'indicaciones' => 'Compresión y hielo local. Mastografía postclip.'],
                'shipment' => ['days' => 42, 'lab' => 0, 'received' => true],
                'result' => ['data' => ['category' => 'maligno', 'diagnosis' => 'Carcinoma ductal in situ de alto grado con necrosis central y microcalcificaciones.', 'pathologist_name' => 'Dra. Patóloga de Ejemplo', 'lab_report_number' => 'PN-2026-0412'], 'reported' => 35, 'received' => 34],
                'correlation' => ['data' => ['concordance' => 'concordante', 'final_category' => '6', 'recommendation' => 'cirugia', 'rationale' => 'Hallazgo histológico explica las calcificaciones biopsiadas.'], 'signed' => 33, 'due' => 30],
                'notified' => 32, 'channel' => 'presencial',
                'done' => ['days' => 25, 'note' => 'Referencia a cirugía oncológica entregada a la paciente'],
            ],
            6 => [
                'patient' => ['first_name' => 'Patricia Guadalupe', 'paternal_last_name' => 'Mora', 'maternal_last_name' => 'Vega', 'gender' => 'Femenino', 'birth_date' => '1975-09-17'],
                'type' => 'Biopsia con aguja gruesa de mama guiada por ultrasonido', 'day' => -20, 'status' => StudyStatus::EN_PROCESO, 'performed' => true,
                'pre' => ['indication' => 'Masa irregular de márgenes espiculados con sombra acústica.', 'target_organ' => 'mama', 'target_site' => 'Unión de cuadrantes superiores', 'laterality' => 'izquierda', 'prior_classification_system' => 'BI-RADS', 'prior_classification' => '5', 'anticoagulant_status' => 'ninguno'],
                'specimens' => [['fixative' => 'formol_10', 'site' => 'Masa UCS', 'cores' => 4]],
                'note' => $breastNote,
                'shipment' => ['days' => 20, 'lab' => 0, 'received' => true],
                'result' => ['data' => ['category' => 'benigno', 'diagnosis' => 'Tejido mamario con cambios fibroquísticos; sin evidencia de neoplasia en el material enviado.', 'pathologist_name' => 'Dra. Patóloga de Ejemplo', 'lab_report_number' => 'PN-2026-0533'], 'reported' => 13, 'received' => 12],
                'correlation' => ['data' => ['concordance' => 'discordante', 'final_category' => '5', 'recommendation' => 'rebiopsia', 'rationale' => 'Lesión BI-RADS 5 con resultado benigno inespecífico: probable muestra no representativa.'], 'signed' => 11, 'due' => 30],
                'notified' => 10, 'channel' => 'telefono',
            ],
            7 => [
                'patient' => ['first_name' => 'Laura Beatriz', 'paternal_last_name' => 'Cisneros', 'maternal_last_name' => 'Peña', 'gender' => 'Femenino', 'birth_date' => '1984-12-03'],
                'type' => 'BAAF de tiroides guiada por ultrasonido', 'day' => -250, 'status' => StudyStatus::ENTREGADO, 'performed' => true,
                'pre' => ['indication' => 'Nódulo tiroideo sólido isoecoico de 16 mm.', 'target_organ' => 'tiroides', 'target_site' => 'Lóbulo tiroideo, tercio medio', 'laterality' => 'derecha', 'prior_classification_system' => 'TI-RADS', 'prior_classification' => 'TR3', 'anticoagulant_status' => 'ninguno'],
                'specimens' => [['fixative' => 'alcohol', 'site' => 'Nódulo tiroideo'], ['fixative' => 'alcohol', 'site' => 'Nódulo tiroideo']],
                'note' => $thyroidNote,
                'shipment' => ['days' => 250, 'lab' => 2, 'received' => true],
                'result' => ['data' => ['category' => 'benigno', 'diagnosis' => 'Nódulo folicular benigno (Bethesda II).', 'pathologist_name' => 'Dr. Citopatólogo de Ejemplo', 'lab_report_number' => 'CS-2026-0098'], 'reported' => 243, 'received' => 242],
                'correlation' => ['data' => ['concordance' => 'concordante', 'final_category' => 'TR3', 'recommendation' => 'seguimiento_6m', 'rationale' => 'Citología benigna concordante con TI-RADS 3.'], 'signed' => 241, 'due' => 182],
                'notified' => 240, 'channel' => 'presencial',
            ],
            8 => [
                'patient' => ['first_name' => 'Ramón Esteban', 'paternal_last_name' => 'Quiroz', 'maternal_last_name' => 'Díaz', 'gender' => 'Masculino', 'birth_date' => '1953-06-11'],
                'type' => 'Biopsia hepática guiada por tomografía', 'day' => -12, 'status' => StudyStatus::EN_PROCESO, 'performed' => true,
                'pre' => ['indication' => 'Lesión focal hepática de 35 mm en paciente con antecedente oncológico.', 'target_organ' => 'higado', 'target_site' => 'Segmento VI', 'laterality' => 'no_aplica', 'anticoagulant_status' => 'suspendido', 'anticoagulant_detail' => 'Enoxaparina suspendida 24 h antes'],
                'specimens' => [['fixative' => 'formol_10', 'site' => 'Lesión segmento VI', 'cores' => 1], ['fixative' => 'formol_10', 'site' => 'Lesión segmento VI', 'cores' => 1]],
                'note' => ['guia' => 'TC', 'tecnica' => 'Abordaje intercostal derecho con sistema coaxial 17G y aguja trucut 18G bajo control tomográfico.', 'aguja' => 'Coaxial 17G / trucut 18G', 'pases' => 2, 'hallazgos' => 'Dos cilindros de coloración pardo-blanquecina. Sin hematoma en el control.', 'complicaciones' => 'Dolor leve en el sitio de punción', 'indicaciones' => 'Reposo 6 horas, vigilancia de signos vitales.'],
                'shipment' => ['days' => 12, 'lab' => 1, 'received' => true],
                'result' => ['data' => ['category' => 'maligno', 'diagnosis' => 'Metástasis de adenocarcinoma; inmunohistoquímica compatible con origen colorrectal (CK20+, CDX2+).', 'pathologist_name' => 'Dr. Patólogo de Ejemplo', 'lab_report_number' => 'PD-2026-1187'], 'reported' => 3, 'received' => 2],
            ],
        ];
    }
}

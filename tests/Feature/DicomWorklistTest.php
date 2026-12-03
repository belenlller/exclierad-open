<?php

namespace Tests\Feature;

use App\Domain\Pacs\Worklist\AccessionNumber;
use App\Domain\Pacs\Worklist\WorklistPublisher;
use App\Domain\Patients\Services\PatientMergeService;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\DicomWorklistEntry;
use App\Models\Patient;
use App\Models\Study;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\Feature\Concerns\UsesDicomWorklist;
use Tests\TestCase;

/**
 * Modality Worklist (cédula 97, IHE SWF y PIR): al registrar la admisión el RIS escribe el archivo de
 * worklist con DCMTK, wlmscpfs lo sirve por C-FIND y se retira al cancelar o al avanzar el estudio.
 * Paciente corregido o unificado: la worklist pendiente se reescribe. Datos ficticios.
 */
class DicomWorklistTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;
    use UsesDicomWorklist;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    /** Admisión por la lista de trabajo (la ruta real de recepción). */
    private function admit(array $extra = []): Study
    {
        $patient = Patient::create([
            'first_name' => 'Ana Lucía', 'paternal_last_name' => 'Muñoz', 'maternal_last_name' => 'Ficticia',
            'gender' => 'F', 'birth_date' => '1985-03-04', 'municipality' => 'NO ESPECIFICADO', 'phone_primary' => '5500000001',
        ]);
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $this->actingAs($recepcion)->post(route('studies.store'), [
            'patient_id' => $patient->id,
            'doctor_id' => null,
            'branch_id' => $this->main->id,
            'payer_id' => $this->payer->id,
            'study_type_ids' => [$this->studyType->id],
            ...$extra,
        ])->assertSessionHasNoErrors();

        return Study::latest('id')->firstOrFail();
    }

    private function mriRoom(string $aet = 'RM_SALA1'): \App\Models\Equipment
    {
        $eq = $this->equipmentIn($this->main, 'Resonador sala 1');
        $eq->update(['ae_title' => $aet, 'station_name' => 'RMSALA1', 'mwl_enabled' => true]);

        return $eq;
    }

    public function test_al_admitir_se_escribe_la_worklist_con_paciente_examen_y_sala(): void
    {
        $this->mriRoom();
        $study = $this->admit();

        $files = $this->worklistFiles();
        $this->assertCount(1, $files);
        $dump = $this->dcmdump($files[0]);

        $accession = AccessionNumber::for($study);
        $this->assertStringContainsString("(0008,0050) SH [{$accession}]", $dump);
        $this->assertStringContainsString('(0010,0010) PN [MUÑOZ FICTICIA^ANA LUCÍA]', $dump);
        $this->assertStringContainsString("(0010,0020) LO [{$study->patient_id}]", $dump);
        $this->assertStringContainsString('(0010,0030) DA [19850304]', $dump);
        $this->assertStringContainsString('(0008,0060) CS [MR]', $dump);
        $this->assertStringContainsString('(0040,0001) AE [RM_SALA1]', $dump);
        $this->assertStringContainsString('(0040,0010) SH [RMSALA1]', $dump);
        $this->assertStringContainsString('(0040,0011) SH [Resonador sala ', $dump);
        $this->assertStringContainsString('(0032,1060) LO [RM de prueba]', $dump);
        $this->assertStringContainsString('(0040,0002) DA ['.$study->study_date->format('Ymd').']', $dump);

        $entry = DicomWorklistEntry::where('study_id', $study->id)->firstOrFail();
        $this->assertSame(DicomWorklistEntry::SCHEDULED, $entry->status);
        $this->assertStringStartsWith('2.25.', $entry->study_instance_uid);
        $this->assertStringContainsString("(0020,000d) UI [{$entry->study_instance_uid}]", $dump);
        $this->assertTrue(AuditLog::where('action', 'MWL_PUBLISHED')->where('study_id', $study->id)->exists());
    }

    public function test_wlmscpfs_entrega_el_procedimiento_por_c_find_a_la_modalidad(): void
    {
        $bin = rtrim((string) config('dicom.dcmtk_bin'), '/');
        if (! is_executable($bin.'/wlmscpfs') || ! is_executable($bin.'/findscu')) {
            $this->markTestSkipped('Sin wlmscpfs o findscu');
        }
        $this->mriRoom();
        $study = $this->admit();
        $this->equipmentIn($this->main, 'Resonador sala 2')->update(['ae_title' => 'RM_SALA2', 'mwl_enabled' => true]);

        $port = random_int(30000, 39000);
        $server = Process::start([$bin.'/wlmscpfs', '-dfp', $this->mwlDir, (string) $port]);
        try {
            usleep(400_000);
            $query = $this->mwlDir.'/query.dcm';
            file_put_contents($this->mwlDir.'/query.dump', implode("\n", [
                '(0008,0050) SH []', '(0010,0010) PN []', '(0010,0020) LO []', '(0020,000d) UI []',
                '(0040,0100) SQ', '(fffe,e000) -', '(0008,0060) CS []', '(0040,0001) AE [RM_SALA1]',
                '(0040,0002) DA []', '(0040,0009) SH []', '(fffe,e00d) -', '(fffe,e0dd) -',
            ])."\n");
            Process::run([$bin.'/dump2dcm', '-q', $this->mwlDir.'/query.dump', $query])->throw();

            $own = Process::run([$bin.'/findscu', '-W', '-v', '-aec', 'TEST_MWL', '127.0.0.1', (string) $port, $query]);
            $this->assertStringContainsString(AccessionNumber::for($study), $own->output().$own->errorOutput());
            $this->assertStringContainsString("[{$study->patient_id}", $own->output().$own->errorOutput());

            // Otra sala no lo ve: el procedimiento está programado en RM_SALA1.
            $other = str_replace('RM_SALA1', 'RM_SALA2', file_get_contents($this->mwlDir.'/query.dump'));
            file_put_contents($this->mwlDir.'/query2.dump', $other);
            Process::run([$bin.'/dump2dcm', '-q', $this->mwlDir.'/query2.dump', $this->mwlDir.'/query2.dcm'])->throw();
            $foreign = Process::run([$bin.'/findscu', '-W', '-v', '-aec', 'TEST_MWL', '127.0.0.1', (string) $port, $this->mwlDir.'/query2.dcm']);
            $this->assertStringNotContainsString(AccessionNumber::for($study), $foreign->output().$foreign->errorOutput());
        } finally {
            $server->signal(SIGTERM);
        }
    }

    public function test_sin_sala_asignada_se_programa_en_todas_las_salas_de_esa_modalidad(): void
    {
        $this->mriRoom('RM_A');
        $this->equipmentIn($this->main, 'Resonador B')->update(['ae_title' => 'RM_B', 'mwl_enabled' => true]);
        // Un equipo sin worklist no recibe nada.
        $this->equipmentIn($this->main, 'Resonador C')->update(['ae_title' => 'RM_C', 'mwl_enabled' => false]);

        $study = $this->admit();
        $dump = $this->dcmdump($this->worklistFiles()[0]);
        $this->assertStringContainsString('(0040,0001) AE [RM_A\\RM_B]', $dump);

        // Con sala asignada, solo esa.
        $b = \App\Models\Equipment::where('ae_title', 'RM_B')->first();
        $study->update(['equipment_id' => $b->id]);
        $this->assertStringContainsString('(0040,0001) AE [RM_B]', $this->dcmdump($this->worklistFiles()[0]));
        $this->assertTrue(AuditLog::where('action', 'MWL_UPDATED')->where('study_id', $study->id)->exists());
    }

    public function test_cambiar_los_servicios_en_recepcion_publica_la_otra_modalidad(): void
    {
        $study = $this->admit();
        $ct = \App\Models\Modality::firstOrCreate(['code' => 'TC'], ['name' => 'Tomografía']);
        $tc = \App\Models\StudyType::create(['modality_id' => $ct->id, 'name' => 'TC de prueba', 'active' => true]);

        $admin = $this->staff(UserRole::ADMIN, $this->main);
        $this->actingAs($admin)->put(route('studies.update', $study->id), [
            'patient_id' => $study->patient_id, 'payer_id' => $this->payer->id, 'doctor_id' => null,
            'technician_id' => null, 'radiologist_id' => null,
            'study_date' => $study->study_date->format('Y-m-d H:i:s'),
            'study_type_ids' => [$tc->id],
        ])->assertSessionHasNoErrors();

        $files = $this->worklistFiles();
        $this->assertCount(1, $files, 'la RM sale y entra la TC');
        $this->assertStringContainsString('(0008,0060) CS [CT]', $this->dcmdump($files[0]));
        $this->assertSame(DicomWorklistEntry::REMOVED, DicomWorklistEntry::where('modality_code', 'MR')->first()->status);
    }

    public function test_cancelar_retira_el_procedimiento_de_la_worklist(): void
    {
        $study = $this->admit();
        $this->assertCount(1, $this->worklistFiles());

        $admin = $this->staff(UserRole::ADMIN, $this->main);
        $this->actingAs($admin)->post(route('studies.cancel', $study), ['cancel_reason' => 'Paciente no toleró el estudio'])
            ->assertSessionHasNoErrors();

        $this->assertSame([], $this->worklistFiles());
        $entry = DicomWorklistEntry::where('study_id', $study->id)->firstOrFail();
        $this->assertSame(DicomWorklistEntry::REMOVED, $entry->status);
        $this->assertSame('Estudio cancelado', $entry->status_reason);
        $this->assertTrue(AuditLog::where('action', 'MWL_REMOVED')->where('study_id', $study->id)->exists());
    }

    public function test_al_pasar_a_interpretacion_sale_de_la_worklist(): void
    {
        $study = $this->admit();
        $study->update(['status' => StudyStatus::EN_REVISION]);

        $this->assertSame([], $this->worklistFiles());
        $this->assertSame(DicomWorklistEntry::REMOVED, DicomWorklistEntry::firstOrFail()->status);
    }

    public function test_la_cita_agendada_no_entra_hasta_la_admision_salvo_que_la_instancia_lo_pida(): void
    {
        $recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $this->actingAs($recepcion)->post(route('agenda.store'), $this->appointment($this->main))->assertSessionHasNoErrors();
        $study = Study::latest('id')->firstOrFail();
        $this->assertSame(StudyStatus::AGENDADO, $study->status);
        $this->assertSame([], $this->worklistFiles());

        config(['dicom.mwl.publish_scheduled' => true]);
        app(WorklistPublisher::class)->syncStudy($study->fresh());
        $this->assertCount(1, $this->worklistFiles());
    }

    public function test_corregir_al_paciente_reescribe_su_worklist_pendiente(): void
    {
        $study = $this->admit();
        $before = $this->dcmdump($this->worklistFiles()[0]);
        $this->assertStringContainsString('ANA LUCÍA', $before);

        $study->patient->update(['first_name' => 'Ana María', 'birth_date' => '1985-04-03']);

        $after = $this->dcmdump($this->worklistFiles()[0]);
        $this->assertStringContainsString('(0010,0010) PN [MUÑOZ FICTICIA^ANA MARÍA]', $after);
        $this->assertStringContainsString('(0010,0030) DA [19850403]', $after);
        // El procedimiento es el mismo: mismo AccessionNumber y mismo StudyInstanceUID.
        $entry = DicomWorklistEntry::firstOrFail();
        $this->assertStringContainsString("[{$entry->study_instance_uid}]", $after);
    }

    public function test_unificar_expedientes_lleva_la_worklist_al_expediente_vigente(): void
    {
        $study = $this->admit();
        $alias = $study->patient;
        $target = Patient::create([
            'first_name' => 'Ana Lucía', 'paternal_last_name' => 'Muñoz', 'maternal_last_name' => 'Ficticia',
            'gender' => 'F', 'birth_date' => '1985-03-04', 'municipality' => 'NO ESPECIFICADO', 'phone_primary' => '5500000009',
        ]);
        $this->assertStringContainsString("(0010,0020) LO [{$alias->id}]", $this->dcmdump($this->worklistFiles()[0]));

        $admin = $this->staff(UserRole::ADMIN, $this->main);
        $merge = app(PatientMergeService::class)->merge($alias, $target, $admin, 'Duplicado de prueba');

        $this->assertStringContainsString("(0010,0020) LO [{$target->id}]", $this->dcmdump($this->worklistFiles()[0]));

        // Revertir regresa la worklist al expediente original.
        app(PatientMergeService::class)->revert($merge, $admin, 'Prueba de reversa');
        $this->assertStringContainsString("(0010,0020) LO [{$alias->id}]", $this->dcmdump($this->worklistFiles()[0]));
    }

    public function test_apagada_no_escribe_nada(): void
    {
        config(['dicom.mwl.enabled' => false]);
        $this->admit();

        $this->assertSame([], $this->worklistFiles());
        $this->assertSame(0, DicomWorklistEntry::count());
    }

    public function test_el_repaso_publica_lo_que_falta_y_retira_lo_vencido(): void
    {
        config(['dicom.mwl.enabled' => false]);
        $study = $this->admit();
        $this->assertSame([], $this->worklistFiles());

        config(['dicom.mwl.enabled' => true]);
        $this->artisan('rad:mwl-sync')->expectsOutputToContain('publicados=1')->assertSuccessful();
        $this->assertCount(1, $this->worklistFiles());

        // Pasada la retención sin adquirirse, sale sola.
        DB::table('studies')->where('id', $study->id)->update(['study_date' => now()->subDays(10)]);
        $this->artisan('rad:mwl-sync')->expectsOutputToContain('publicados=0')->assertSuccessful();
        $this->assertSame([], $this->worklistFiles());
        $this->assertSame('Fuera de la fecha de la worklist', DicomWorklistEntry::firstOrFail()->status_reason);
    }

    public function test_la_pantalla_dicom_muestra_el_servicio_y_lo_ultimo_publicado_sin_nombres(): void
    {
        $study = $this->admit();
        $admin = $this->staff(UserRole::ADMIN, $this->main);

        $this->actingAs($admin)->get('/dicom')->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->component('DicomConfig')
                ->where('services.mwl.enabled', true)
                ->where('services.recent.0.study_id', $study->id)
                ->where('services.recent.0.accession_number', AccessionNumber::for($study))
                ->where('services.recent.0.status', DicomWorklistEntry::SCHEDULED)
                ->missing('services.recent.0.patient'));
    }

    public function test_el_accession_number_regresa_al_folio(): void
    {
        $this->assertSame('A00000042', AccessionNumber::for(42));
        $this->assertSame(42, AccessionNumber::studyId('A00000042'));
        $this->assertNull(AccessionNumber::studyId('X123'));
        $this->assertNull(AccessionNumber::studyId(''));
    }
}

<?php

namespace Tests\Feature;

use App\Domain\Pacs\Dimse\DicomCodec;
use App\Domain\Pacs\Worklist\AccessionNumber;
use App\Domain\Pacs\Worklist\WorklistPublisher;
use App\Enums\StudyStatus;
use App\Models\AuditLog;
use App\Models\DicomMppsStep;
use App\Models\DicomWorklistEntry;
use App\Models\Study;
use App\Models\StudyNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\Feature\Concerns\SpeaksDimse;
use Tests\Feature\Concerns\UsesDicomWorklist;
use Tests\TestCase;

/**
 * MPPS (cédula 109, IHE SWF): la modalidad avisa inicio, fin o suspensión de la adquisición por
 * N-CREATE / N-SET y el estudio se mueve con los estados que ya existen. La conversación DICOM pasa por
 * el código real del receptor (DicomScpAssociation) sobre un par de sockets. Datos ficticios.
 */
class DicomMppsTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;
    use SpeaksDimse;
    use UsesDicomWorklist;

    private const PPS_UID = '2.25.1111111111111111111111';

    private Study $study;

    private DicomWorklistEntry $entry;

    protected function setUp(): void
    {
        parent::setUp();
        // La cita se publica desde que se agenda, para ver la transición AGENDADO → EN_PROCESO por MPPS.
        config(['dicom.mwl.publish_scheduled' => true]);
        $eq = $this->equipmentIn($this->main, 'Resonador sala 1');
        $eq->update(['ae_title' => 'RM_SALA1', 'mwl_enabled' => true]);
        $this->study = $this->studyIn($this->main, StudyStatus::AGENDADO, now()->setTime(9, 30)->toDateTimeString());
        app(WorklistPublisher::class)->syncStudy($this->study);
        $this->entry = DicomWorklistEntry::where('study_id', $this->study->id)->firstOrFail();
    }

    /** N-CREATE como lo arma una modalidad que tomó el procedimiento de la worklist. */
    private function inProgress(?string $spsId = null, ?string $accession = null): array
    {
        return [
            '00080060' => 'MR',
            '00100020' => (string) $this->study->patient_id,
            '00400252' => 'IN PROGRESS',
            '00400241' => 'RM_SALA1',
            '00400244' => now()->format('Ymd'),
            '00400245' => '093500',
            '00400254' => 'RM de prueba',
            '00400270' => [[
                '00080050' => $accession ?? $this->entry->accession_number,
                '0020000D' => $this->entry->study_instance_uid,
                '00400009' => $spsId ?? $this->entry->sps_id,
                '00401001' => $this->entry->requested_procedure_id,
            ]],
            '00400340' => [],
        ];
    }

    private function completed(): array
    {
        $image = fn (string $n) => ['00081150' => '1.2.840.10008.5.1.4.1.1.4', '00081155' => "2.25.9{$n}"];

        return [
            '00400252' => 'COMPLETED',
            '00400250' => now()->format('Ymd'),
            '00400251' => '095000',
            '00400340' => [
                ['0020000E' => '2.25.71', '00081140' => [$image('1'), $image('2')]],
                ['0020000E' => '2.25.72', '00081140' => [$image('3')]],
            ],
        ];
    }

    private function dimseStatus(array $response): int
    {
        return (int) DicomCodec::us($response, '00000900');
    }

    public function test_c_echo_y_negociacion(): void
    {
        $r = $this->converse($this->associateRq().$this->cEcho().$this->releaseRq());

        $this->assertSame([0x02, 0x04, 0x06], $r['pdus'], 'AC, respuesta y RP');
        $this->assertSame([1 => 0, 3 => 0], $r['accepted'], 'MPPS y Verification aceptados');
        $this->assertSame(0x8030, DicomCodec::us($r['responses'][0], '00000100'));
        $this->assertSame(0x0000, $this->dimseStatus($r['responses'][0]));
    }

    public function test_inicio_y_fin_de_la_adquisicion_mueven_el_estudio_y_retiran_la_worklist(): void
    {
        $this->assertCount(1, $this->worklistFiles());
        // Integración 2.0: los siete estados de la matriz 2 (TestState) se derivan de lo que mueve MPPS por ExamProgress.
        $this->assertSame(\App\Enums\TestState::CITADO, \App\Enums\TestState::for($this->study->fresh()));

        $r = $this->converse($this->associateRq().$this->nCreate(self::PPS_UID, $this->inProgress()).$this->releaseRq());
        $this->assertSame(0x8140, DicomCodec::us($r['responses'][0], '00000100'));
        $this->assertSame(0x0000, $this->dimseStatus($r['responses'][0]));
        $this->assertSame(self::PPS_UID, DicomCodec::str($r['responses'][0], '00001000'));

        $this->study->refresh();
        $this->assertSame(StudyStatus::EN_PROCESO, $this->study->status, 'AGENDADO → EN_PROCESO');
        $step = DicomMppsStep::firstOrFail();
        $this->assertSame('IN PROGRESS', $step->status);
        $this->assertSame($this->study->id, $step->study_id);
        $this->assertSame('MODALIDAD1', $step->calling_aet);
        $this->assertSame(DicomWorklistEntry::IN_PROGRESS, $this->entry->fresh()->status);
        $this->assertCount(1, $this->worklistFiles(), 'mientras adquiere sigue publicado');
        $this->assertTrue(AuditLog::where('action', 'MPPS_IN_PROGRESS')->where('study_id', $this->study->id)->exists());
        // El cambio pasó por ExamProgress (única puerta del avance en sala), con source «mpps».
        $this->assertNotNull($this->study->admitted_at);
        $this->assertNotNull($this->study->exam_started_at);
        $started = AuditLog::where('action', 'STUDY_EXAM_STARTED')->where('study_id', $this->study->id)->firstOrFail();
        $this->assertSame('mpps', $started->new_values['source']);
        $this->assertSame(\App\Enums\TestState::COMENZADO, \App\Enums\TestState::for($this->study->fresh()));

        $r = $this->converse($this->associateRq().$this->nSet(self::PPS_UID, $this->completed()).$this->releaseRq());
        $this->assertSame(0x8120, DicomCodec::us($r['responses'][0], '00000100'));
        $this->assertSame(0x0000, $this->dimseStatus($r['responses'][0]));

        $step->refresh();
        $this->assertSame('COMPLETED', $step->status);
        $this->assertSame(2, $step->series_count);
        $this->assertSame(3, $step->instances_count);
        $this->assertSame(DicomWorklistEntry::COMPLETED, $this->entry->fresh()->status);
        $this->assertSame([], $this->worklistFiles(), 'adquirido: sale de la worklist');
        $this->assertSame(StudyStatus::EN_PROCESO, $this->study->fresh()->status, 'queda pendiente de interpretar');
        $this->assertTrue(AuditLog::where('action', 'MPPS_COMPLETED')->where('study_id', $this->study->id)->exists());
        $this->assertNotNull($this->study->fresh()->exam_completed_at);
        $this->assertTrue(AuditLog::where('action', 'STUDY_EXAM_COMPLETED')->where('study_id', $this->study->id)->exists());
        $this->assertSame(\App\Enums\TestState::FINALIZADO, \App\Enums\TestState::for($this->study->fresh()));

        // Guardar el estudio después no lo regresa a la worklist.
        $this->study->fresh()->update(['notes' => 'nota']);
        $this->assertSame([], $this->worklistFiles());

        // Un paso terminado ya no se modifica.
        $r = $this->converse($this->associateRq().$this->nSet(self::PPS_UID, ['00400252' => 'DISCONTINUED']).$this->releaseRq());
        $this->assertSame(0x0110, $this->dimseStatus($r['responses'][0]));
    }

    public function test_suspendido_deja_el_procedimiento_en_la_worklist_para_repetirlo(): void
    {
        $this->converse($this->associateRq().$this->nCreate(self::PPS_UID, $this->inProgress()).$this->releaseRq());
        $r = $this->converse($this->associateRq().$this->nSet(self::PPS_UID, [
            '00400252' => 'DISCONTINUED',
            '00400281' => [['00080100' => '110514', '00080102' => 'DCM', '00080104' => 'Incorrect worklist entry selected']],
        ]).$this->releaseRq());

        $this->assertSame(0x0000, $this->dimseStatus($r['responses'][0]));
        $this->assertSame('DISCONTINUED', DicomMppsStep::firstOrFail()->status);
        $this->assertSame('Incorrect worklist entry selected', DicomMppsStep::firstOrFail()->discontinuation_reason);
        $this->assertSame(DicomWorklistEntry::DISCONTINUED, $this->entry->fresh()->status);
        $this->assertCount(1, $this->worklistFiles());
        $this->assertSame(StudyStatus::EN_PROCESO, $this->study->fresh()->status);
        $this->assertTrue(AuditLog::where('action', 'MPPS_DISCONTINUED')->exists());
        // ExamProgress::discontinue: vuelve a «admitido» (sin hora de inicio) y deja una nota de la etapa.
        $this->assertNull($this->study->fresh()->exam_started_at);
        $this->assertTrue(StudyNote::where('study_id', $this->study->id)->where('body', 'like', '%Incorrect worklist entry selected%')->exists());
        $this->assertTrue(AuditLog::where('action', 'STUDY_EXAM_DISCONTINUED')->where('study_id', $this->study->id)->exists());
    }

    public function test_en_espera_heredado_pasa_a_en_proceso_por_mpps(): void
    {
        $this->study->forceFill(['status' => StudyStatus::EN_ESPERA])->save();

        $r = $this->converse($this->associateRq().$this->nCreate(self::PPS_UID, $this->inProgress()).$this->releaseRq());

        $this->assertSame(0x0000, $this->dimseStatus($r['responses'][0]));
        $this->study->refresh();
        $this->assertSame(StudyStatus::EN_PROCESO, $this->study->status);
        $this->assertNotNull($this->study->exam_started_at);
    }

    public function test_estudio_cancelado_acepta_el_mpps_sin_moverse(): void
    {
        $this->study->forceFill(['status' => StudyStatus::CANCELADO])->save();

        $r = $this->converse($this->associateRq().$this->nCreate(self::PPS_UID, $this->inProgress()).$this->releaseRq());

        // La adquisición ya ocurrió: el MPPS se acepta, el estudio no cambia y la bitácora dice por qué.
        $this->assertSame(0x0000, $this->dimseStatus($r['responses'][0]));
        $this->assertSame(StudyStatus::CANCELADO, $this->study->fresh()->status);
        $this->assertNull($this->study->fresh()->exam_started_at);
        $log = AuditLog::where('action', 'MPPS_IN_PROGRESS')->where('study_id', $this->study->id)->firstOrFail();
        $this->assertStringContainsString('El estudio no cambió', $log->description);
    }

    public function test_sin_sps_se_reconoce_por_accession_number(): void
    {
        $r = $this->converse($this->associateRq().$this->nCreate(self::PPS_UID, $this->inProgress('', AccessionNumber::for($this->study))).$this->releaseRq());

        $this->assertSame(0x0000, $this->dimseStatus($r['responses'][0]));
        $this->assertSame($this->entry->id, DicomMppsStep::firstOrFail()->worklist_entry_id);
    }

    public function test_procedimiento_no_programado_se_registra_sin_estudio(): void
    {
        $data = $this->inProgress('NOEXISTE', 'Z999');
        $data['00400270'][0]['0020000D'] = '2.25.42';
        $r = $this->converse($this->associateRq().$this->nCreate(self::PPS_UID, $data).$this->releaseRq());

        $this->assertSame(0x0000, $this->dimseStatus($r['responses'][0]));
        $this->assertNull(DicomMppsStep::firstOrFail()->study_id);
        $this->assertSame(StudyStatus::AGENDADO, $this->study->fresh()->status);
    }

    public function test_errores_del_protocolo(): void
    {
        // N-SET de un paso que no existe.
        $r = $this->converse($this->associateRq().$this->nSet('2.25.404', ['00400252' => 'COMPLETED']).$this->releaseRq());
        $this->assertSame(0x0112, $this->dimseStatus($r['responses'][0]));

        // N-CREATE que no abre en IN PROGRESS.
        $bad = $this->inProgress();
        $bad['00400252'] = 'COMPLETED';
        $r = $this->converse($this->associateRq().$this->nCreate(self::PPS_UID, $bad).$this->releaseRq());
        $this->assertSame(0x0106, $this->dimseStatus($r['responses'][0]));

        // N-CREATE duplicado.
        $this->converse($this->associateRq().$this->nCreate(self::PPS_UID, $this->inProgress()).$this->releaseRq());
        $r = $this->converse($this->associateRq().$this->nCreate(self::PPS_UID, $this->inProgress()).$this->releaseRq());
        $this->assertSame(0x0111, $this->dimseStatus($r['responses'][0]));
    }

    public function test_ae_llamado_estricto_rechaza_la_asociacion(): void
    {
        [$modality, $scp] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fwrite($modality, $this->associateRq('OTRO_AE'));
        (new \App\Domain\Pacs\Dimse\DicomScpAssociation(app(\App\Domain\Pacs\Mpps\MppsProcessor::class), 'RIS_MPPS', true, 2))->serve($scp);
        fclose($scp);
        $raw = stream_get_contents($modality);

        $this->assertSame(0x03, ord($raw[0]), 'A-ASSOCIATE-RJ');
    }
}

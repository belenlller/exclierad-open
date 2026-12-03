<?php

namespace Tests\Feature\Seguridad;

use App\Domain\Pacs\Dimse\DicomCodec;
use App\Domain\Pacs\Dimse\DicomScpAssociation;
use App\Domain\Pacs\Mpps\MppsPeerPolicy;
use App\Domain\Pacs\Mpps\MppsProcessor;
use App\Domain\Pacs\Worklist\AccessionNumber;
use App\Domain\Pacs\Worklist\WorklistPublisher;
use App\Enums\StudyStatus;
use App\Models\AuditLog;
use App\Models\DicomMppsStep;
use App\Models\DicomWorklistEntry;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\Feature\Concerns\SpeaksDimse;
use Tests\Feature\Concerns\UsesDicomWorklist;
use Tests\TestCase;

/**
 * Revisión de seguridad 2.0, I4 e I5 (la versión de la revisión, en la rama seguridad/revision-2-0, pasaba
 * mientras el defecto existía; esta afirma el comportamiento seguro). Datos ficticios.
 */
class DimseMppsTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;
    use SpeaksDimse;
    use UsesDicomWorklist;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Setting::flushCache();
        config(['dicom.mwl.publish_scheduled' => true]);
        $eq = $this->equipmentIn($this->main, 'Resonador sala 1');
        $eq->update(['ae_title' => 'RM_SALA1', 'ip_address' => '10.20.0.11', 'mwl_enabled' => true]);
    }

    /** Asociación con la política de equipos permitidos, como la arma rad:mpps-scp. */
    private function talk(string $bytes, ?string $peerIp, int $maxMessage = 1048576, int $associationSeconds = 120): array
    {
        [$modality, $scp] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = null;
        if (strlen($bytes) <= 4096) {
            fwrite($modality, $bytes);
        } else {
            // Más de lo que cabe en el búfer del par de sockets: lo escribe un hijo mientras el SCP lee.
            if (! function_exists('pcntl_fork')) {
                $this->markTestSkipped('Sin pcntl.');
            }
            $pid = pcntl_fork();
            if ($pid === 0) {
                fclose($scp);
                @fwrite($modality, $bytes);
                posix_kill(getmypid(), SIGKILL);
            }
        }
        (new DicomScpAssociation(app(MppsProcessor::class), 'RIS_MPPS', false, 2,
            acceptCalling: fn (string $calling) => MppsPeerPolicy::allows($calling, $peerIp),
            maxMessageBytes: $maxMessage, associationSeconds: $associationSeconds))->serve($scp);
        fclose($scp);
        if ($pid !== null) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
        }
        $raw = (string) stream_get_contents($modality);
        fclose($modality);

        return ['raw' => $raw, 'responses' => $this->parseScpReply($raw)['responses']];
    }

    private function inProgress(string $accession, ?string $studyUid = null, ?string $spsId = null): array
    {
        return ['00400252' => 'IN PROGRESS', '00080060' => 'MR', '00400270' => [array_filter([
            '00080050' => $accession, '0020000D' => $studyUid, '00400009' => $spsId,
        ])]];
    }

    public function test_i4_un_ae_que_no_es_equipo_permitido_no_abre_asociacion(): void
    {
        // El escenario de la revisión: AE llamado cualquiera, AE que llama «INTRUSO», estudio sin worklist.
        $study = $this->studyIn($this->main, StudyStatus::AGENDADO, now()->setTime(9, 0)->toDateTimeString());
        $r = $this->talk($this->associateRq('CUALQUIERA', 'INTRUSO')
            .$this->nCreate('2.25.4242', $this->inProgress(AccessionNumber::for($study)))
            .$this->nSet('2.25.4242', ['00400252' => 'DISCONTINUED', '00400281' => [['00080104' => 'Motivo inventado']]])
            .$this->releaseRq(), '203.0.113.66');

        // A-ASSOCIATE-RJ permanente, usuario del servicio, «AE que llama no reconocido».
        $this->assertSame([0x03, 1, 1, 3], [ord($r['raw'][0]), ord($r['raw'][7]), ord($r['raw'][8]), ord($r['raw'][9])]);
        $this->assertSame(0, DicomMppsStep::count());
        $this->assertSame(StudyStatus::AGENDADO, $study->fresh()->status);
        $this->assertFalse(AuditLog::where('action', 'MPPS_DISCONTINUED')->exists());

        // Variantes: el AE de un equipo pero desde otra IP; sin IP; y un equipo inactivo desde su IP.
        foreach (['203.0.113.66', null] as $ip) {
            $this->assertSame(0x03, ord($this->talk($this->associateRq('RIS_MPPS', 'RM_SALA1').$this->releaseRq(), $ip)['raw'][0]));
        }
        \App\Models\Equipment::where('ae_title', 'RM_SALA1')->update(['active' => false]);
        $this->assertSame(0x03, ord($this->talk($this->associateRq('RIS_MPPS', 'RM_SALA1').$this->releaseRq(), '10.20.0.11')['raw'][0]));
        // El equipo activo desde su IP sí (C-ECHO).
        \App\Models\Equipment::where('ae_title', 'RM_SALA1')->update(['active' => true]);
        $ok = $this->talk($this->associateRq('RIS_MPPS', 'rm_sala1').$this->cEcho().$this->releaseRq(), '10.20.0.11');
        $this->assertSame(0x02, ord($ok['raw'][0]), 'A-ASSOCIATE-AC');
        $this->assertSame(0x0000, (int) DicomCodec::us($ok['responses'][0], '00000900'));
    }

    public function test_i4_sin_worklist_el_accession_predecible_no_mueve_ningun_estudio(): void
    {
        $study = $this->studyIn($this->main, StudyStatus::AGENDADO, now()->setTime(9, 0)->toDateTimeString());
        DicomWorklistEntry::query()->delete();
        $r = $this->talk($this->associateRq('RIS_MPPS', 'RM_SALA1')
            .$this->nCreate('2.25.4243', $this->inProgress(AccessionNumber::for($study)))
            .$this->nSet('2.25.4243', ['00400252' => 'DISCONTINUED'])
            .$this->releaseRq(), '10.20.0.11');

        // El paso se registra (la adquisición ocurrió) pero sin estudio: nada cambia.
        $this->assertSame(0x0000, (int) DicomCodec::us($r['responses'][0], '00000900'));
        $this->assertNull(DicomMppsStep::sole()->study_id);
        $this->assertSame(StudyStatus::AGENDADO, $study->fresh()->status);
    }

    public function test_i4_con_worklist_solo_liga_el_study_instance_uid_que_publico_el_ris(): void
    {
        $study = $this->studyIn($this->main, StudyStatus::AGENDADO, now()->setTime(9, 30)->toDateTimeString());
        app(WorklistPublisher::class)->syncStudy($study);
        $entry = DicomWorklistEntry::where('study_id', $study->id)->firstOrFail();
        $this->assertStringStartsWith('2.25.', $entry->study_instance_uid);

        // Accession y SPS ID (predecibles) sin el StudyInstanceUID, o con uno inventado: no se liga.
        $this->talk($this->associateRq('RIS_MPPS', 'RM_SALA1').$this->nCreate('2.25.5001', $this->inProgress($entry->accession_number, null, $entry->sps_id)).$this->releaseRq(), '10.20.0.11');
        $this->talk($this->associateRq('RIS_MPPS', 'RM_SALA1').$this->nCreate('2.25.5002', $this->inProgress($entry->accession_number, '2.25.123', $entry->sps_id)).$this->releaseRq(), '10.20.0.11');
        $this->assertSame([null, null], DicomMppsStep::orderBy('id')->pluck('study_id')->all());
        $this->assertSame(StudyStatus::AGENDADO, $study->fresh()->status);

        // Con el UID de la worklist (lo que copia la modalidad que tomó el procedimiento): se liga.
        $this->talk($this->associateRq('RIS_MPPS', 'RM_SALA1').$this->nCreate('2.25.5003', $this->inProgress($entry->accession_number, $entry->study_instance_uid, $entry->sps_id)).$this->releaseRq(), '10.20.0.11');
        $this->assertSame($study->id, DicomMppsStep::where('sop_instance_uid', '2.25.5003')->value('study_id'));
        $this->assertSame(StudyStatus::EN_PROCESO, $study->fresh()->status);
    }

    public function test_i5_un_dataset_en_fragmentos_sin_fin_se_corta_al_pasar_el_tope(): void
    {
        // Fragmentos de dataset sin el bit de «último»: antes se acumulaban sin límite entre PDU.
        $assoc = $this->associateRq('RIS_MPPS', 'RM_SALA1');
        $command = DicomCodec::encodeCommand([0x0002 => MppsProcessor::SOP_CLASS, 0x0100 => 0x0140, 0x0110 => 1, 0x0800 => 0x0102, 0x1000 => '2.25.6001']);
        $bytes = $assoc.$this->pdata(1, 0x03, $command);
        $chunk = str_repeat("\0", 15000);
        for ($i = 0; $i < 10; $i++) {
            $bytes .= $this->pdata(1, 0x00, $chunk);
        }
        $r = $this->talk($bytes.$this->releaseRq(), '10.20.0.11', maxMessage: 64 * 1024);

        $this->assertSame(0x07, ord(substr($r['raw'], -10, 1)), 'A-ABORT al final');
        $this->assertSame(0, DicomMppsStep::count());
    }

    public function test_i5_la_asociacion_tiene_plazo_total_aunque_lleguen_bytes(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Sin pcntl.');
        }
        [$modality, $scp] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = pcntl_fork();
        if ($pid === 0) {
            // Un P-DATA válido de 100 bytes que llega de a uno cada 0.3 s durante 8 s: nunca se agota el plazo
            // por lectura (2 s) y la asociación seguiría viva medio minuto.
            fclose($scp);
            fwrite($modality, $this->associateRq('RIS_MPPS', 'RM_SALA1').chr(0x04)."\0".pack('N', 100));
            for ($i = 0; $i < 26; $i++) {
                @fwrite($modality, "\0");
                usleep(300000);
            }
            posix_kill(getmypid(), SIGKILL);
        }
        fclose($modality);
        $t = microtime(true);
        (new DicomScpAssociation(app(MppsProcessor::class), 'RIS_MPPS', false, 2, associationSeconds: 1))->serve($scp);
        $elapsed = microtime(true) - $t;
        fclose($scp);
        posix_kill($pid, SIGKILL);
        pcntl_waitpid($pid, $status);

        $this->assertLessThan(3.0, $elapsed);
    }

    public function test_i10_el_receptor_escucha_por_omision_solo_en_la_interfaz_configurada(): void
    {
        $this->assertSame('127.0.0.1', config('dicom.mpps.host'));
        $this->artisan('rad:mwl-scp', ['--check' => true, '--port' => 31999])
            ->expectsOutputToContain('--max-associations')
            ->assertSuccessful();
        // Reglas de pf con las IP de los equipos (requisito de instalación, docs/DICOM_MWL_MPPS.md).
        $this->artisan('rad:mwl-scp', ['--pf' => true])->expectsOutputToContain('10.20.0.11')->assertSuccessful();
    }

    /** PDV en un P-DATA-TF: $header 0x01 comando, 0x02 último. */
    private function pdata(int $pcId, int $header, string $value): string
    {
        $pdv = pack('N', strlen($value) + 2).chr($pcId).chr($header).$value;

        return chr(0x04)."\0".pack('N', strlen($pdv)).$pdv;
    }
}

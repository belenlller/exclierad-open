<?php

namespace App\Domain\Pacs\Mpps;

use App\Domain\Pacs\Dimse\DicomCodec;
use App\Domain\Pacs\Dimse\NormalizedHandler;
use App\Domain\Pacs\Worklist\WorklistPublisher;
use App\Domain\Workflow\ExamProgress;
use App\Domain\Workflow\WorkflowException;
use App\Models\AuditLog;
use App\Models\DicomMppsStep;
use App\Models\DicomWorklistEntry;
use App\Models\Study;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Modality Performed Procedure Step (PS3.4 F.7, IHE SWF RAD-6 y RAD-7) conectado a los estados que el
 * estudio ya tiene, sin flujo aparte: todo cambio del estudio pasa por App\Domain\Workflow\ExamProgress con
 * source 'mpps', la misma puerta que usan recepción y la lista de trabajo.
 *  - IN PROGRESS (N-CREATE): ExamProgress::start(). Una cita AGENDADA o EN_ESPERA queda admitida y
 *    EN_PROCESO, y se marca la hora de inicio de la adquisición.
 *  - COMPLETED (N-SET): ExamProgress::complete(). El estudio sigue EN_PROCESO, que es «pendiente de
 *    interpretar», y el procedimiento sale de la worklist para que no se repita.
 *  - DISCONTINUED (N-SET): ExamProgress::discontinue(). El estudio vuelve a «admitido» con una nota y el
 *    procedimiento se queda en la worklist para repetirlo; cancelar sigue siendo decisión del personal.
 * Si el estudio no admite el paso (por ejemplo, está cancelado), el MPPS se acepta igual, porque la
 * adquisición ya ocurrió, y la bitácora dice por qué el estudio no cambió.
 * Todo queda en la bitácora (audit_log) con acciones MPPS_*, sin el nombre del paciente.
 */
class MppsProcessor implements NormalizedHandler
{
    public const SOP_CLASS = '1.2.840.10008.3.1.2.3.3';

    // Estados DIMSE (PS3.7 C) y comentarios de error del MPPS (PS3.4 F.7.2.2).
    public const SUCCESS = 0x0000;
    public const INVALID_ATTRIBUTE_VALUE = 0x0106;
    public const PROCESSING_FAILURE = 0x0110;
    public const DUPLICATE_INSTANCE = 0x0111;
    public const NO_SUCH_INSTANCE = 0x0112;

    private const STATUSES = [DicomMppsStep::IN_PROGRESS, DicomMppsStep::COMPLETED, DicomMppsStep::DISCONTINUED];

    public function __construct(
        private readonly WorklistPublisher $worklist,
        private readonly ExamProgress $progress,
    ) {}

    public function sopClassUid(): string
    {
        return self::SOP_CLASS;
    }

    public function nCreate(string $sopInstanceUid, array $dataset, string $callingAet): int
    {
        $status = strtoupper((string) DicomCodec::str($dataset, '00400252'));
        if ($status !== DicomMppsStep::IN_PROGRESS) {
            // El N-CREATE solo puede abrir el paso en IN PROGRESS (PS3.4 F.7.2.1).
            return self::INVALID_ATTRIBUTE_VALUE;
        }
        if (DicomMppsStep::where('sop_instance_uid', $sopInstanceUid)->exists()) {
            return self::DUPLICATE_INSTANCE;
        }

        $scheduled = DicomCodec::items($dataset, '00400270')[0] ?? [];
        $accession = DicomCodec::str($scheduled, '00080050') ?? DicomCodec::str($dataset, '00080050');
        $spsId = DicomCodec::str($scheduled, '00400009');
        $studyUid = DicomCodec::str($scheduled, '0020000D') ?? DicomCodec::str($dataset, '0020000D');
        $modality = DicomCodec::str($dataset, '00080060');

        return DB::transaction(function () use ($sopInstanceUid, $dataset, $callingAet, $accession, $spsId, $studyUid, $modality) {
            // Solo procedimientos de la worklist, ligados por su StudyInstanceUID (revisión de seguridad 2.0, I4).
            $entry = $this->findEntry($spsId, $accession, $studyUid, $modality);
            $study = $entry?->study;

            $step = DicomMppsStep::create([
                'sop_instance_uid' => $sopInstanceUid,
                'study_id' => $study?->id,
                'worklist_entry_id' => $entry?->id,
                'status' => DicomMppsStep::IN_PROGRESS,
                'calling_aet' => $this->cut($callingAet, 16),
                'modality' => $this->cut($modality, 16),
                'accession_number' => $this->cut($accession, 16),
                'sps_id' => $this->cut($spsId, 16),
                'study_instance_uid' => $this->cut($studyUid, 64),
                'performed_station_aet' => $this->cut(DicomCodec::str($dataset, '00400241'), 16),
                'procedure_description' => $this->cut(DicomCodec::str($dataset, '00400254'), 64),
                'started_at' => $this->dateTime($dataset, '00400244', '00400245'),
            ]);

            $entry?->update(['status' => DicomWorklistEntry::IN_PROGRESS, 'status_reason' => "MPPS de {$step->calling_aet}"]);

            $moved = null;
            if ($study) {
                $before = $study->status;
                $problem = $this->advance(fn () => $this->progress->start($study, null, 'mpps'));
                $moved = $problem ?? ($study->status !== $before ? $before->label().' → '.$study->status->label() : null);
            }

            $this->audit('MPPS_IN_PROGRESS', $step, $study,
                "La modalidad {$step->calling_aet} inició la adquisición ({$step->modality}, ".($step->accession_number ?? 'sin AccessionNumber').')'
                .($moved ? ". Estudio: {$moved}" : '')
                .($study ? '' : '. Sin estudio programado que coincida'));

            return self::SUCCESS;
        });
    }

    public function nSet(string $sopInstanceUid, array $dataset, string $callingAet): int
    {
        $step = DicomMppsStep::where('sop_instance_uid', $sopInstanceUid)->first();
        if (! $step) {
            return self::NO_SUCH_INSTANCE;
        }
        // Un paso COMPLETED o DISCONTINUED ya no se modifica (PS3.4 F.7.2.2.2).
        if ($step->isFinal()) {
            return self::PROCESSING_FAILURE;
        }

        $newStatus = strtoupper((string) (DicomCodec::str($dataset, '00400252') ?? $step->status));
        if (! in_array($newStatus, self::STATUSES, true)) {
            return self::INVALID_ATTRIBUTE_VALUE;
        }

        return DB::transaction(function () use ($step, $dataset, $newStatus) {
            $series = DicomCodec::items($dataset, '00400340');
            $instances = 0;
            foreach ($series as $s) {
                $instances += count(DicomCodec::items($s, '00081140')) + count(DicomCodec::items($s, '00400220'));
            }
            $reasonItem = DicomCodec::items($dataset, '00400281')[0] ?? [];

            $step->fill([
                'status' => $newStatus,
                'ended_at' => $this->dateTime($dataset, '00400250', '00400251') ?? ($newStatus !== DicomMppsStep::IN_PROGRESS ? now() : null),
                'series_count' => $series !== [] ? count($series) : $step->series_count,
                'instances_count' => $series !== [] ? $instances : $step->instances_count,
                'discontinuation_reason' => $this->cut(DicomCodec::str($reasonItem, '00080104') ?? DicomCodec::str($reasonItem, '00080100'), 64),
            ]);
            if ($description = DicomCodec::str($dataset, '00400254')) {
                $step->procedure_description = $this->cut($description, 64);
            }
            $step->save();

            $entry = $step->worklistEntry;
            $study = $step->study;

            if ($newStatus === DicomMppsStep::COMPLETED) {
                if ($entry) {
                    $this->worklist->retire($entry, DicomWorklistEntry::COMPLETED, "Adquisición terminada (MPPS de {$step->calling_aet})");
                }
                $problem = $study ? $this->advance(fn () => $this->progress->complete($study, null, 'mpps')) : null;
                // Matriz 2, renglones 47 y 48: dosis e insumos que informa la modalidad. Nunca rechaza el MPPS.
                if ($study) {
                    try {
                        app(\App\Domain\Matriz2\AcquisitionImporter::class)->fromMpps($study, $dataset);
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
                $this->audit('MPPS_COMPLETED', $step, $study,
                    "La modalidad {$step->calling_aet} terminó la adquisición ({$step->modality}, ".($step->accession_number ?? 'sin AccessionNumber')
                    .", {$step->series_count} series, {$step->instances_count} imágenes)".($problem ? ". {$problem}" : ''));
            } elseif ($newStatus === DicomMppsStep::DISCONTINUED) {
                $entry?->update(['status' => DicomWorklistEntry::DISCONTINUED, 'status_reason' => $this->cut('Suspendido: '.($step->discontinuation_reason ?? 'sin motivo'), 120)]);
                if ($study) {
                    $this->advance(fn () => $this->progress->discontinue($study, 'MPPS de '.$step->calling_aet.': '.($step->discontinuation_reason ?? 'sin motivo'), null, 'mpps'));
                }
                $this->audit('MPPS_DISCONTINUED', $step, $study,
                    "La modalidad {$step->calling_aet} suspendió la adquisición ({$step->modality}, ".($step->accession_number ?? 'sin AccessionNumber').')'
                    .($step->discontinuation_reason ? ". Motivo: {$step->discontinuation_reason}" : '').'. Sigue en la worklist para repetirse.');
            }

            return self::SUCCESS;
        });
    }

    /**
     * Corre un paso de ExamProgress. Si el estudio no lo admite (WorkflowException), devuelve el motivo para la
     * bitácora del MPPS en lugar de rechazar el mensaje: la adquisición ya ocurrió en la modalidad.
     */
    private function advance(\Closure $step): ?string
    {
        try {
            $step();

            return null;
        } catch (WorkflowException $e) {
            return 'El estudio no cambió: '.$e->getMessage();
        }
    }

    /**
     * Procedimiento programado de la worklist. El que liga es el StudyInstanceUID (0020,000D), que el RIS genera
     * al azar al publicar y la modalidad copia de la worklist (en el N-CREATE es obligatorio, PS3.4 F.7.2.1).
     * AccessionNumber y SPS ID son predecibles (prefijo + folio): solo desempatan entre procedimientos con ese
     * mismo UID. Sin UID que coincida no se liga ningún estudio: el paso queda registrado sin estudio
     * (revisión de seguridad 2.0, I4; antes, un AccessionNumber bastaba para mover cualquier estudio).
     */
    private function findEntry(?string $spsId, ?string $accession, ?string $studyUid, ?string $modality): ?DicomWorklistEntry
    {
        if ($studyUid === null || trim($studyUid) === '') {
            return null;
        }
        $candidates = DicomWorklistEntry::where('study_instance_uid', trim($studyUid))->get();
        if ($candidates->count() <= 1) {
            return $candidates->first();
        }

        return ($spsId ? $candidates->firstWhere('sps_id', $spsId) : null)
            ?? ($accession && $modality ? $candidates->first(fn ($e) => $e->accession_number === $accession && $e->dicom_modality === strtoupper($modality)) : null)
            ?? ($modality ? $candidates->firstWhere('dicom_modality', strtoupper($modality)) : null)
            ?? $candidates->first();
    }

    private function dateTime(array $ds, string $dateTag, string $timeTag): ?Carbon
    {
        $date = DicomCodec::str($ds, $dateTag);
        if (! $date || ! preg_match('/^\d{8}$/', $date)) {
            return null;
        }
        $time = preg_replace('/[^0-9]/', '', explode('.', (string) DicomCodec::str($ds, $timeTag))[0]);
        $time = str_pad(substr($time, 0, 6), 6, '0');

        try {
            return Carbon::createFromFormat('YmdHis', $date.$time);
        } catch (\Throwable) {
            return null;
        }
    }

    private function cut(?string $v, int $max): ?string
    {
        return $v === null ? null : mb_substr($v, 0, $max);
    }

    private function audit(string $action, DicomMppsStep $step, ?Study $study, string $description): void
    {
        AuditLog::create([
            'user_id' => null,
            'action' => $action,
            'patient_id' => $study?->patient_id,
            'study_id' => $study?->id,
            'model_type' => DicomMppsStep::class,
            'model_id' => $step->id,
            'description' => $description,
            'new_values' => [
                'sop_instance_uid' => $step->sop_instance_uid,
                'status' => $step->status,
                'accession_number' => $step->accession_number,
                'study_instance_uid' => $step->study_instance_uid,
            ],
        ]);
    }
}

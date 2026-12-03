<?php

namespace App\Domain\Pacs\Worklist;

use App\Enums\StudyStatus;
use App\Models\AuditLog;
use App\Models\DicomWorklistEntry;
use App\Models\Equipment;
use App\Models\Study;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

/**
 * Modality Worklist con DCMTK (docs/DICOM_MWL_MPPS.md). Mantiene un archivo `.wl` por procedimiento
 * programado (estudio + modalidad) en `<dicom.mwl.dir>/<AE del servidor MWL>/`, que `wlmscpfs` sirve
 * por C-FIND a las modalidades:
 *  - Se publica al registrar la admisión (estudio EN_PROCESO) y, si la instancia lo pide, al agendar.
 *  - Se reescribe si cambian el paciente (corrección o unificación, IHE PIR), el servicio o la sala.
 *  - Se retira al cancelar, cuando el estudio avanza a interpretación, cuando el MPPS avisa que la
 *    adquisición terminó o cuando pasa la retención sin adquirirse.
 * La verdad del estudio sigue en `studies.status`: este servicio solo la refleja hacia las modalidades.
 */
final class WorklistPublisher
{
    public function enabled(): bool
    {
        return (bool) config('dicom.mwl.enabled');
    }

    /** ¿El estudio debe estar en la worklist según su estado y su fecha? */
    public function eligible(Study $study): bool
    {
        $status = $study->status;
        $byStatus = $status === StudyStatus::EN_PROCESO
            || ($status === StudyStatus::AGENDADO && config('dicom.mwl.publish_scheduled'));
        if (! $byStatus || ! $study->study_date) {
            return false;
        }
        $from = now()->subDays(max(0, (int) config('dicom.mwl.retention_days', 3)))->startOfDay();

        return $study->study_date->greaterThanOrEqualTo($from);
    }

    /** Pone la worklist del estudio al día. No lanza: un error queda en la entrada y en el log. */
    public function syncStudy(Study $study): void
    {
        if (! $this->enabled()) {
            return;
        }
        $existing = DicomWorklistEntry::where('study_id', $study->id)->get()->keyBy('modality_code');
        if (! $this->eligible($study) && $existing->whereIn('status', DicomWorklistEntry::PUBLISHED_STATES)->isEmpty()) {
            return;
        }

        // Copia fresca: quien guardó pudo traer servicios o paciente ya cargados de antes del cambio.
        $study = $study->fresh(['patient', 'studyTypes.modality', 'branch', 'equipment', 'doctor', 'technician']);
        if (! $study) {
            return;
        }
        $groups = $this->eligible($study) ? $this->groups($study) : collect();

        foreach ($existing as $code => $entry) {
            if (! $groups->has($code) && in_array($entry->status, DicomWorklistEntry::PUBLISHED_STATES, true)) {
                $this->retire($entry, DicomWorklistEntry::REMOVED, $this->removalReason($study));
            }
        }

        foreach ($groups as $code => $group) {
            $entry = $existing->get($code);
            // Lo ya adquirido no vuelve a la worklist.
            if ($entry?->status === DicomWorklistEntry::COMPLETED) {
                continue;
            }
            try {
                $this->publish($study, $code, $group, $entry);
            } catch (Throwable $e) {
                report($e);
                $entry ??= DicomWorklistEntry::where('study_id', $study->id)->where('modality_code', $code)->first();
                $entry?->update(['status' => DicomWorklistEntry::ERROR, 'status_reason' => mb_substr($e->getMessage(), 0, 120)]);
            }
        }
    }

    /** Vuelve a escribir la worklist pendiente de un paciente (corrección de datos o unificación). */
    public function syncPatient(int $patientId): void
    {
        if (! $this->enabled()) {
            return;
        }
        Study::where('patient_id', $patientId)
            ->where(fn ($q) => $q->whereIn('id', DicomWorklistEntry::published()->select('study_id'))
                ->orWhere('study_date', '>=', now()->subDays((int) config('dicom.mwl.retention_days', 3))->startOfDay()))
            ->get()
            ->each(fn (Study $s) => $this->syncStudy($s));
    }

    /** Pone al día los estudios con worklist publicada y los que deberían tenerla. @return array<string,int> */
    public function syncAll(): array
    {
        $counts = ['revisados' => 0, 'publicados' => 0, 'retirados_por_tiempo' => 0];
        if (! $this->enabled()) {
            return $counts;
        }
        $from = now()->subDays(max(0, (int) config('dicom.mwl.retention_days', 3)))->startOfDay();
        $statuses = [StudyStatus::EN_PROCESO->value];
        if (config('dicom.mwl.publish_scheduled')) {
            $statuses[] = StudyStatus::AGENDADO->value;
        }

        $ids = Study::whereIn('status', $statuses)->where('study_date', '>=', $from)->pluck('id')
            ->merge(DicomWorklistEntry::published()->pluck('study_id'))->unique();

        foreach ($ids->chunk(200) as $chunk) {
            foreach (Study::whereIn('id', $chunk)->get() as $study) {
                $before = DicomWorklistEntry::where('study_id', $study->id)->published()->count();
                $this->syncStudy($study);
                $after = DicomWorklistEntry::where('study_id', $study->id)->published()->count();
                $counts['revisados']++;
                $counts['publicados'] += $after;
                if ($after < $before && ! $this->eligible($study)) {
                    $counts['retirados_por_tiempo'] += $before - $after;
                }
            }
        }

        return $counts;
    }

    /** Quita el archivo de la worklist y deja la entrada con su estado final. */
    public function retire(DicomWorklistEntry $entry, string $status, string $reason): void
    {
        $this->deleteFile($entry->file_name);
        $entry->update([
            'status' => $status,
            'status_reason' => mb_substr($reason, 0, 120),
            'removed_at' => now(),
            'content_hash' => null,
        ]);

        $study = $entry->study;
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'MWL_REMOVED',
            'patient_id' => $study?->patient_id,
            'study_id' => $entry->study_id,
            'description' => "Worklist DICOM retirada ({$entry->dicom_modality}, {$entry->accession_number}): {$reason}",
            'new_values' => ['accession_number' => $entry->accession_number, 'sps_id' => $entry->sps_id, 'status' => $status],
        ]);
    }

    /**
     * Servicios del estudio agrupados por modalidad de imagen.
     *
     * @return Collection<string, array{dicom: string, modality_id: int, names: list<string>}>
     */
    private function groups(Study $study): Collection
    {
        $map = (array) config('dicom.mwl.modality_map', []);
        $groups = [];
        foreach ($study->studyTypes as $type) {
            $code = strtoupper((string) $type->modality?->code);
            if ($code === '' || ! isset($map[$code])) {
                continue;
            }
            $groups[$code] ??= ['dicom' => $map[$code], 'modality_id' => (int) $type->modality_id, 'names' => []];
            $groups[$code]['names'][] = (string) $type->name;
        }

        return collect($groups);
    }

    private function publish(Study $study, string $code, array $group, ?DicomWorklistEntry $entry): void
    {
        $stations = $this->stations($study, $group['modality_id']);
        $mwlAet = $this->mwlAet($study);
        $accession = AccessionNumber::for($study);
        $procedureId = substr($accession.$code, 0, 16);
        $isNew = $entry === null;

        $entry ??= new DicomWorklistEntry([
            'study_id' => $study->id,
            'modality_code' => $code,
            'study_instance_uid' => DicomUid::generate(),
            'status' => DicomWorklistEntry::SCHEDULED,
        ]);
        $entry->fill([
            'dicom_modality' => $group['dicom'],
            'mwl_aet' => $mwlAet,
            'station_aets' => $stations->pluck('ae_title')->implode('\\') ?: null,
            'accession_number' => $accession,
            'requested_procedure_id' => $procedureId,
            'sps_id' => $procedureId,
        ]);
        if (in_array($entry->status, [DicomWorklistEntry::REMOVED, DicomWorklistEntry::ERROR], true)) {
            $entry->status = DicomWorklistEntry::SCHEDULED;
            $entry->status_reason = null;
            $entry->removed_at = null;
        }

        $dump = $this->dump($study, $entry, $group, $stations);
        $hash = hash('sha256', $dump);
        $fileName = $mwlAet.'/'.$entry->sps_id.'.wl';
        $path = $this->root().'/'.$fileName;

        if ($entry->content_hash === $hash && $entry->file_name === $fileName && is_file($path)) {
            $entry->save();

            return;
        }

        $this->writeFile($mwlAet, $path, $dump);
        if ($entry->file_name && $entry->file_name !== $fileName) {
            $this->deleteFile($entry->file_name);
        }
        $wasPublished = $entry->exists && $entry->content_hash !== null;
        $entry->fill(['file_name' => $fileName, 'content_hash' => $hash, 'published_at' => now()])->save();

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $isNew || ! $wasPublished ? 'MWL_PUBLISHED' : 'MWL_UPDATED',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => ($isNew || ! $wasPublished ? 'Enviado a la worklist DICOM' : 'Worklist DICOM actualizada')
                ." ({$entry->dicom_modality}, {$accession}".($entry->station_aets ? ", {$entry->station_aets}" : '').')',
            'new_values' => ['accession_number' => $accession, 'sps_id' => $entry->sps_id, 'station_aets' => $entry->station_aets, 'mwl_aet' => $mwlAet],
        ]);
    }

    /**
     * Equipos que reciben el procedimiento: el asignado al estudio si tiene worklist; si no, todos los de
     * esa modalidad en la unidad con worklist y AE Title. Sin ninguno, el procedimiento se publica sin
     * estación y lo encuentra la modalidad que consulte por tipo de equipo y fecha.
     *
     * @return Collection<int, Equipment>
     */
    private function stations(Study $study, int $modalityId): Collection
    {
        $candidates = Equipment::where('branch_id', $study->branch_id)
            ->where('modality_id', $modalityId)
            ->where('active', true)->where('mwl_enabled', true)
            ->whereNotNull('ae_title')->where('ae_title', '!=', '')
            ->orderBy('sort_order')->orderBy('id')
            ->get();

        $assigned = $study->equipment_id ? $candidates->firstWhere('id', $study->equipment_id) : null;

        return $assigned ? collect([$assigned]) : $candidates->values();
    }

    private function mwlAet(Study $study): string
    {
        $aet = $study->branch?->dicom_aet ?: (string) config('dicom.mwl.aet', 'RIS_MWL');

        return self::aet($aet) ?: 'RIS_MWL';
    }

    /** AE Title válido como nombre de carpeta: mayúsculas, sin espacios ni separadores. */
    public static function aet(string $aet): string
    {
        return substr(preg_replace('/[^A-Z0-9_\-]/', '', strtoupper(trim($aet))), 0, 16);
    }

    /** Texto para dump2dcm (formato de dcmdump). */
    private function dump(Study $study, DicomWorklistEntry $entry, array $group, Collection $stations): string
    {
        $patient = $study->patient;
        $family = trim(implode(' ', array_filter([$patient?->paternal_last_name, $patient?->maternal_last_name])));
        $name = $this->pn($family).'^'.$this->pn((string) $patient?->first_name);
        $description = $this->text(implode(', ', array_unique($group['names'])), 64);
        $single = $stations->count() === 1 ? $stations->first() : null;
        $doctor = $this->pn((string) $study->doctor?->name);
        $date = $study->study_date;

        $lines = [
            '(0008,0005) CS ['.config('dicom.mwl.charset', 'ISO_IR 100').']',
            '(0008,0050) SH ['.$entry->accession_number.']',
            '(0008,0080) LO ['.$this->text((string) $study->branch?->name, 64).']',
            '(0008,0090) PN ['.$doctor.']',
            '(0010,0010) PN ['.$name.']',
            '(0010,0020) LO ['.$study->patient_id.']',
            '(0010,0030) DA ['.($patient?->birth_date && $patient->birth_date->format('Y-m-d') !== '1900-01-01' ? $patient->birth_date->format('Ymd') : '').']',
            '(0010,0040) CS ['.(in_array($patient?->gender, ['M', 'F'], true) ? $patient->gender : 'O').']',
            '(0020,000d) UI ['.$entry->study_instance_uid.']',
            '(0032,1032) PN ['.$doctor.']',
            '(0032,1060) LO ['.$description.']',
            '(0038,0010) LO ['.$study->id.']',
            '(0040,0100) SQ',
            '(fffe,e000) -',
            '(0008,0060) CS ['.$group['dicom'].']',
            '(0040,0001) AE ['.$stations->map(fn ($e) => self::aet((string) $e->ae_title))->implode('\\').']',
            '(0040,0002) DA ['.$date->format('Ymd').']',
            '(0040,0003) TM ['.$date->format('His').']',
            '(0040,0006) PN ['.$this->pn((string) $study->technician?->name).']',
            '(0040,0007) LO ['.$description.']',
            '(0040,0009) SH ['.$entry->sps_id.']',
            '(0040,0010) SH ['.$this->text((string) ($single?->station_name ?: $single?->name), 16).']',
            '(0040,0011) SH ['.$this->text((string) $single?->name, 16).']',
            '(fffe,e00d) -',
            '(fffe,e0dd) -',
            '(0040,1001) SH ['.$entry->requested_procedure_id.']',
            '(0040,1003) SH [ROUTINE]',
            '(0008,1110) SQ',
            '(fffe,e0dd) -',
            '(0008,1120) SQ',
            '(fffe,e0dd) -',
        ];

        $text = implode("\n", $lines)."\n";

        return config('dicom.mwl.charset', 'ISO_IR 100') === 'ISO_IR 192'
            ? $text
            : mb_convert_encoding($text, 'ISO-8859-1', 'UTF-8');
    }

    /** Componente de nombre (PN): sin separadores DICOM ni corchetes, en mayúsculas. */
    private function pn(string $v): string
    {
        return $this->text(mb_strtoupper(str_replace(['^', '='], ' ', $v)), 64);
    }

    /** Texto seguro para el formato de dump: sin corchetes, barras invertidas ni saltos. */
    private function text(string $v, int $max): string
    {
        $v = preg_replace('/[\[\]\\\\\r\n\t]+/u', ' ', $v);

        return trim(mb_substr(preg_replace('/\s+/u', ' ', (string) $v), 0, $max));
    }

    private function removalReason(Study $study): string
    {
        return match (true) {
            $study->status === StudyStatus::CANCELADO => 'Estudio cancelado',
            $study->status === StudyStatus::AGENDADO && ! config('dicom.mwl.publish_scheduled') => 'Cita sin admisión',
            ! $this->eligible($study) && in_array($study->status, [StudyStatus::EN_PROCESO, StudyStatus::AGENDADO], true) => 'Fuera de la fecha de la worklist',
            $study->status !== StudyStatus::EN_PROCESO && $study->status !== StudyStatus::AGENDADO => 'El estudio pasó a '.$study->status->label(),
            default => 'El servicio ya no es de esa modalidad',
        };
    }

    private function root(): string
    {
        return rtrim((string) config('dicom.mwl.dir'), '/');
    }

    private function writeFile(string $mwlAet, string $path, string $dump): void
    {
        $dir = dirname($path);
        File::ensureDirectoryExists($dir, 0775);
        // wlmscpfs exige un `lockfile` en la carpeta de cada AE.
        if (! is_file($dir.'/lockfile')) {
            touch($dir.'/lockfile');
        }

        $base = $dir.'/.'.basename($path, '.wl').'.'.getmypid();
        file_put_contents($base.'.dump', $dump);
        $bin = rtrim((string) config('dicom.dcmtk_bin'), '/').'/dump2dcm';
        $result = Process::run([$bin, '-q', '+te', $base.'.dump', $base.'.tmp']);
        @unlink($base.'.dump');
        if (! $result->successful() || ! is_file($base.'.tmp')) {
            @unlink($base.'.tmp');
            throw new RuntimeException('dump2dcm falló: '.trim($result->errorOutput() ?: $result->output()));
        }
        // Renombrar es atómico: wlmscpfs nunca lee un archivo a medias.
        if (! rename($base.'.tmp', $path)) {
            @unlink($base.'.tmp');
            throw new RuntimeException('No se pudo dejar el archivo de worklist.');
        }
    }

    private function deleteFile(?string $fileName): void
    {
        if ($fileName && is_file($this->root().'/'.$fileName)) {
            @unlink($this->root().'/'.$fileName);
        }
    }
}

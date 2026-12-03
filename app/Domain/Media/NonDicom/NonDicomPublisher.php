<?php

namespace App\Domain\Media\NonDicom;

use App\Domain\Media\PacsStoreClient;
use App\Models\AuditLog;
use App\Models\ClinicalFile;
use App\Models\DicomEncapsulation;
use App\Models\Study;
use App\Services\InterpretationPdfService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Publica objetos no DICOM en el PACS: los lleva al estándar (Encapsulator), los manda por C-STORE
 * (PacsStoreClient), deja el registro con sus metadatos (dicom_encapsulations) y la bitácora. Lo usan la
 * pantalla (manual), el informe aprobado (numeral 52) y la integración por carpeta de entrada (rad:no-dicom).
 */
class NonDicomPublisher
{
    public function __construct(
        private readonly Encapsulator $encapsulator,
        private readonly PacsStoreClient $store,
        private readonly InterpretationPdfService $pdf,
    ) {}

    public function ready(): bool
    {
        return $this->store->configured();
    }

    /** Adjunto del expediente o de la orden (clinical_files). */
    public function publishClinicalFile(ClinicalFile $file, ?int $userId): DicomEncapsulation
    {
        $file->loadMissing(['patient', 'study']);
        if (Encapsulator::kindFor((string) $file->mime) === null) {
            throw new RuntimeException('Este tipo de adjunto no tiene equivalente DICOM.');
        }
        $disk = $file->storageDisk();
        if (! $disk->exists($file->file_path)) {
            throw new RuntimeException('El archivo del adjunto no está en el almacenamiento.');
        }
        $tmp = $this->tempDir();
        try {
            $local = $tmp.'/origen';
            file_put_contents($local, $disk->get($file->file_path));
            $ctx = $file->study ? ObjectContext::forStudy($file->study) : ObjectContext::forPatient($file->patient);
            $source = $file->kind === ClinicalFile::KIND_SOLICITUD ? 'solicitud' : 'expediente';

            return $this->publish($local, (string) $file->mime, (string) ($file->title ?: ClinicalFile::KINDS[$file->kind] ?? 'Adjunto'),
                $ctx, $source, $userId, $file->id, $tmp);
        } finally {
            $this->cleanup($tmp);
        }
    }

    /** Informe aprobado del estudio, en PDF encapsulado dentro del mismo estudio del PACS (numeral 52). */
    public function publishApprovedReport(Study $study, ?int $userId): DicomEncapsulation
    {
        $interpretations = $this->pdf->currentFor($study, approvedOnly: true);
        if ($interpretations->isEmpty()) {
            throw new RuntimeException('El estudio no tiene informes aprobados.');
        }
        $tmp = $this->tempDir();
        try {
            $local = $tmp.'/informe.pdf';
            file_put_contents($local, $this->pdf->buildForStudy($study, $interpretations)->output());

            return $this->publish($local, 'application/pdf', 'Informe radiológico', ObjectContext::forStudy($study),
                'informe', $userId, null, $tmp);
        } finally {
            $this->cleanup($tmp);
        }
    }

    /** Archivo cualquiera con su contexto (integración con sistemas externos). */
    public function publishFile(string $path, string $mime, string $title, ObjectContext $ctx, string $source, ?int $userId): DicomEncapsulation
    {
        $tmp = $this->tempDir();
        try {
            return $this->publish($path, $mime, $title, $ctx, $source, $userId, null, $tmp);
        } finally {
            $this->cleanup($tmp);
        }
    }

    private function publish(string $local, string $mime, string $title, ObjectContext $ctx, string $source, ?int $userId, ?int $fileId, string $tmp): DicomEncapsulation
    {
        if (! $this->store->configured()) {
            throw new RuntimeException('No hay destino DICOM para escribir en el PACS (PACS_STORE_HOST).');
        }
        $maxBytes = (int) config('medios.nondicom.max_mb', 512) * 1024 * 1024;
        if (filesize($local) > $maxBytes) {
            throw new RuntimeException('El archivo rebasa el tamaño permitido.');
        }
        $made = $this->encapsulator->encapsulate($local, $mime, $ctx, $title, $tmp.'/dcm');
        $result = $this->store->send([$made['path']]);
        $ok = $result['sent'] === 1;

        $row = DicomEncapsulation::create([
            'patient_id' => $ctx->patientDbId,
            'study_id' => $ctx->studyDbId,
            'clinical_file_id' => $fileId,
            'created_by' => $userId,
            'source' => $source,
            'title' => mb_substr($title, 0, 128),
            'mime' => mb_substr($mime, 0, 80),
            'kind' => $made['kind'],
            'sha256' => hash_file('sha256', $local),
            'size_bytes' => filesize($local),
            'sop_class_uid' => $made['sop_class_uid'],
            'sop_instance_uid' => $made['sop_instance_uid'],
            'series_instance_uid' => $made['series_instance_uid'],
            'study_instance_uid' => $ctx->studyUid,
            'dicom_patient_id' => $ctx->patientId,
            'accession_number' => $ctx->accession,
            'modality' => $made['modality'],
            'status' => $ok ? 'enviado' : 'error',
            'target' => $result['target'],
            'error' => $ok ? null : 'El PACS rechazó el objeto.',
            'sent_at' => $ok ? now() : null,
        ]);

        AuditLog::create([
            'user_id' => $userId,
            'action' => 'PACS_NON_DICOM_STORE',
            'description' => 'Objeto no DICOM enviado al PACS ('.$made['kind'].', '.$source.')',
            'patient_id' => $ctx->patientDbId,
            'study_id' => $ctx->studyDbId,
            'model_type' => DicomEncapsulation::class,
            'model_id' => $row->id,
            'new_values' => ['sop_instance_uid' => $made['sop_instance_uid'], 'status' => $row->status, 'target' => $result['target']],
        ]);

        if (! $ok) {
            throw new RuntimeException('El PACS rechazó el objeto; quedó registrado con error.');
        }

        return $row;
    }

    private function tempDir(): string
    {
        $dir = storage_path('app/medios/tmp/'.Str::uuid());
        @mkdir($dir, 0770, true);

        return $dir;
    }

    private function cleanup(string $dir): void
    {
        if (is_dir($dir) && str_contains($dir, '/medios/tmp/')) {
            File::deleteDirectory($dir);
        }
    }
}

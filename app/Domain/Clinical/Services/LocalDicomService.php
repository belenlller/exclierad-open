<?php

declare(strict_types=1);

namespace App\Domain\Clinical\Services;

use App\Models\StudyImage;
use App\Support\Zip\ByteBudget;
use App\Support\Zip\ZipExpander;
use App\Support\Zip\ZipLimitExceeded;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Maneja estudios DICOM almacenados localmente (ZIPs en disco o GCS).
 * Extrae archivos, parsea metadata DICOM y genera respuestas DICOMweb.
 *
 * Soporta parsing comprensivo de tags DICOM para compatibilidad con OHIF Viewer v3.
 */
class LocalDicomService
{
    private string $cacheDir;

    /**
     * Tags DICOM requeridos por OHIF Viewer para renderizar imágenes.
     * Formato: 'hexTag' => [group, element, VR, nombre legible]
     *
     * Los tags están en formato little-endian como aparecen en el archivo DICOM.
     */
    private const OHIF_REQUIRED_TAGS = [
        // File Meta Information
        '00020010' => [0x0002, 0x0010, 'UI', 'TransferSyntaxUID'],

        // SOP Common
        '00080016' => [0x0008, 0x0016, 'UI', 'SOPClassUID'],
        '00080018' => [0x0008, 0x0018, 'UI', 'SOPInstanceUID'],

        // General Study
        '00080020' => [0x0008, 0x0020, 'DA', 'StudyDate'],
        '00080030' => [0x0008, 0x0030, 'TM', 'StudyTime'],
        '00080050' => [0x0008, 0x0050, 'SH', 'AccessionNumber'],
        '00080060' => [0x0008, 0x0060, 'CS', 'Modality'],
        '00080070' => [0x0008, 0x0070, 'LO', 'Manufacturer'],
        '00081030' => [0x0008, 0x1030, 'LO', 'StudyDescription'],
        '0008103E' => [0x0008, 0x103E, 'LO', 'SeriesDescription'],

        // Patient
        '00100010' => [0x0010, 0x0010, 'PN', 'PatientName'],
        '00100020' => [0x0010, 0x0020, 'LO', 'PatientID'],

        // Frame of Reference
        '00200052' => [0x0020, 0x0052, 'UI', 'FrameOfReferenceUID'],

        // General Series / Study
        '0020000D' => [0x0020, 0x000D, 'UI', 'StudyInstanceUID'],
        '0020000E' => [0x0020, 0x000E, 'UI', 'SeriesInstanceUID'],
        '00200010' => [0x0020, 0x0010, 'SH', 'StudyID'],
        '00200011' => [0x0020, 0x0011, 'IS', 'SeriesNumber'],
        '00200013' => [0x0020, 0x0013, 'IS', 'InstanceNumber'],
        '00200032' => [0x0020, 0x0032, 'DS', 'ImagePositionPatient'],
        '00200037' => [0x0020, 0x0037, 'DS', 'ImageOrientationPatient'],
        '00201041' => [0x0020, 0x1041, 'DS', 'SliceLocation'],

        // Image Pixel Module
        '00280002' => [0x0028, 0x0002, 'US', 'SamplesPerPixel'],
        '00280004' => [0x0028, 0x0004, 'CS', 'PhotometricInterpretation'],
        '00280008' => [0x0028, 0x0008, 'IS', 'NumberOfFrames'],
        '00280010' => [0x0028, 0x0010, 'US', 'Rows'],
        '00280011' => [0x0028, 0x0011, 'US', 'Columns'],
        '00280030' => [0x0028, 0x0030, 'DS', 'PixelSpacing'],
        '00280100' => [0x0028, 0x0100, 'US', 'BitsAllocated'],
        '00280101' => [0x0028, 0x0101, 'US', 'BitsStored'],
        '00280102' => [0x0028, 0x0102, 'US', 'HighBit'],
        '00280103' => [0x0028, 0x0103, 'US', 'PixelRepresentation'],
        '00281050' => [0x0028, 0x1050, 'DS', 'WindowCenter'],
        '00281051' => [0x0028, 0x1051, 'DS', 'WindowWidth'],
        '00281052' => [0x0028, 0x1052, 'DS', 'RescaleIntercept'],
        '00281053' => [0x0028, 0x1053, 'DS', 'RescaleSlope'],

        // Spacing Between Slices / Slice Thickness
        '00180050' => [0x0018, 0x0050, 'DS', 'SliceThickness'],
        '00180088' => [0x0018, 0x0088, 'DS', 'SpacingBetweenSlices'],

        // PET-specific: Acquisition timing
        '00080022' => [0x0008, 0x0022, 'DA', 'AcquisitionDate'],
        '00080032' => [0x0008, 0x0032, 'TM', 'AcquisitionTime'],

        // PET-specific: Patient demographics for SUV
        '00100040' => [0x0010, 0x0040, 'CS', 'PatientSex'],
        '00101020' => [0x0010, 0x1020, 'DS', 'PatientSize'],
        '00101030' => [0x0010, 0x1030, 'DS', 'PatientWeight'],

        // PET-specific: Nuclear Medicine
        '00280051' => [0x0028, 0x0051, 'CS', 'CorrectedImage'],
        '00541001' => [0x0054, 0x1001, 'CS', 'Units'],
        '00541102' => [0x0054, 0x1102, 'CS', 'DecayCorrection'],
        '00541300' => [0x0054, 0x1300, 'DS', 'FrameReferenceTime'],
        '00181242' => [0x0018, 0x1242, 'IS', 'ActualFrameDuration'],
    ];

    /**
     * Tags que viven DENTRO de RadiopharmaceuticalInformationSequence (0054,0016).
     * Se buscan por brute-force en el binario y luego se anidan en la SQ en el JSON.
     */
    private const RADIOPHARM_SEQ_TAGS = [
        '00181072' => [0x0018, 0x1072, 'TM', 'RadiopharmaceuticalStartTime'],
        '00181074' => [0x0018, 0x1074, 'DS', 'RadionuclideTotalDose'],
        '00181075' => [0x0018, 0x1075, 'DS', 'RadionuclideHalfLife'],
        '00181078' => [0x0018, 0x1078, 'DT', 'RadiopharmaceuticalStartDateTime'],
    ];

    public function __construct()
    {
        $this->cacheDir = storage_path('app/private/dicom-cache');
    }

    /**
     * Resuelve un StudyInstanceUID local (LOCAL-{id} o LEGACY-{id}) a sus archivos DICOM.
     * Extrae el ZIP si no está cacheado y genera un índice de UIDs.
     *
     * @return array{files: array, index: array, study_uid: string}
     */
    public function resolveStudy(string $studyInstanceUid): array
    {
        if (Str::startsWith($studyInstanceUid, 'LOCAL-')) {
            $storedFileId = (int) Str::after($studyInstanceUid, 'LOCAL-');

            return $this->resolveStoredFileStudy($storedFileId, $studyInstanceUid);
        }

        if (Str::startsWith($studyInstanceUid, 'LEGACY-')) {
            $legacyId = (int) Str::after($studyInstanceUid, 'LEGACY-');

            return $this->resolveLegacyStudy($legacyId, $studyInstanceUid);
        }

        throw new RuntimeException("UID no reconocido como local: {$studyInstanceUid}");
    }

    /**
     * Retorna metadata DICOM+JSON para QIDO-RS de un estudio local.
     */
    public function getStudyMetadataJson(string $studyInstanceUid): array
    {
        $resolved = $this->resolveStudy($studyInstanceUid);
        $index = $resolved['index'];

        if (empty($index['studies'])) {
            return [];
        }

        $result = [];
        foreach ($index['studies'] as $realStudyUid => $studyData) {
            $totalInstances = 0;
            $modalities = [];
            foreach ($studyData['series'] ?? [] as $seriesData) {
                $totalInstances += count($seriesData['instances'] ?? []);
                if (! empty($seriesData['modality']) && ! in_array($seriesData['modality'], $modalities, true)) {
                    $modalities[] = $seriesData['modality'];
                }
            }

            $result[] = [
                '0020000D' => ['vr' => 'UI', 'Value' => [$realStudyUid]],
                '00080020' => ['vr' => 'DA', 'Value' => [$studyData['study_date'] ?? '']],
                '00080061' => ['vr' => 'CS', 'Value' => $modalities ?: ['OT']],
                '00081030' => ['vr' => 'LO', 'Value' => [$studyData['description'] ?? 'Estudio Local']],
                '00201208' => ['vr' => 'IS', 'Value' => [$totalInstances]],
                '00100010' => ['vr' => 'PN', 'Value' => [['Alphabetic' => $studyData['patient_name'] ?? '']]],
            ];
        }

        return $result;
    }

    /**
     * Retorna metadata DICOM+JSON para series de un estudio local.
     */
    public function getSeriesMetadataJson(string $studyInstanceUid, ?string $filterSeriesUid = null): array
    {
        $resolved = $this->resolveStudy($studyInstanceUid);
        $index = $resolved['index'];

        $result = [];
        foreach ($index['studies'] ?? [] as $realStudyUid => $studyData) {
            foreach ($studyData['series'] ?? [] as $seriesUid => $seriesData) {
                if ($filterSeriesUid !== null && $seriesUid !== $filterSeriesUid) {
                    continue;
                }

                $result[] = [
                    '0020000D' => ['vr' => 'UI', 'Value' => [$realStudyUid]],
                    '0020000E' => ['vr' => 'UI', 'Value' => [$seriesUid]],
                    '00080060' => ['vr' => 'CS', 'Value' => [$seriesData['modality'] ?? 'OT']],
                    '0008103E' => ['vr' => 'LO', 'Value' => [$seriesData['description'] ?? '']],
                    '00201209' => ['vr' => 'IS', 'Value' => [count($seriesData['instances'] ?? [])]],
                    '00200011' => ['vr' => 'IS', 'Value' => [$seriesData['series_number'] ?? '']],
                ];
            }
        }

        return $result;
    }

    /**
     * Retorna metadata DICOM+JSON para instancias de una serie local.
     * Ahora usa metadata.json completo si existe (necesario para OHIF).
     */
    public function getInstancesMetadataJson(string $studyInstanceUid, string $seriesUid): array
    {
        // Intentar servir metadata completa desde cache
        $completeMetadata = $this->getCompleteSeriesMetadata($studyInstanceUid, $seriesUid);
        if (! empty($completeMetadata)) {
            return $completeMetadata;
        }

        // Fallback al índice básico
        $resolved = $this->resolveStudy($studyInstanceUid);
        $index = $resolved['index'];

        $result = [];
        foreach ($index['studies'] ?? [] as $realStudyUid => $studyData) {
            foreach ($studyData['series'] ?? [] as $sUid => $seriesData) {
                if ($sUid !== $seriesUid) {
                    continue;
                }

                foreach ($seriesData['instances'] ?? [] as $sopUid => $instanceData) {
                    $result[] = [
                        '0020000D' => ['vr' => 'UI', 'Value' => [$realStudyUid]],
                        '0020000E' => ['vr' => 'UI', 'Value' => [$sUid]],
                        '00080018' => ['vr' => 'UI', 'Value' => [$sopUid]],
                        '00080060' => ['vr' => 'CS', 'Value' => [$seriesData['modality'] ?? 'OT']],
                    ];
                }
            }
        }

        return $result;
    }

    /**
     * Retorna metadata completa DICOM+JSON para TODAS las instancias de un estudio.
     * Carga desde metadata.json (cache pre-generada).
     */
    public function getCompleteStudyMetadata(string $studyInstanceUid): array
    {
        $cacheDir = $this->getCacheDirForUid($studyInstanceUid);
        $metadataPath = "{$cacheDir}/metadata.json";

        if (! is_file($metadataPath)) {
            // Generar metadata si no existe
            $this->buildMetadataCache($studyInstanceUid);
        }

        if (! is_file($metadataPath)) {
            return [];
        }

        $metadata = json_decode(file_get_contents($metadataPath), true);

        return $metadata['instances'] ?? [];
    }

    /**
     * Retorna metadata completa DICOM+JSON filtrada por serie.
     */
    public function getCompleteSeriesMetadata(string $studyInstanceUid, string $seriesUid): array
    {
        $allInstances = $this->getCompleteStudyMetadata($studyInstanceUid);

        return array_values(array_filter($allInstances, function (array $instance) use ($seriesUid) {
            $instanceSeriesUid = $instance['0020000E']['Value'][0] ?? null;

            return $instanceSeriesUid === $seriesUid;
        }));
    }

    /**
     * Genera metadata.json con tags DICOM completos de cada instancia.
     * Este archivo es la fuente para los endpoints de metadata de OHIF.
     */
    public function buildMetadataCache(string $studyInstanceUid): void
    {
        $resolved = $this->resolveStudy($studyInstanceUid);
        $index = $resolved['index'];
        $cacheDir = $this->getCacheDirForUid($studyInstanceUid);
        $metadataPath = "{$cacheDir}/metadata.json";

        $allInstances = [];
        $processedCount = 0;

        foreach ($index['studies'] ?? [] as $realStudyUid => $studyData) {
            foreach ($studyData['series'] ?? [] as $seriesUid => $seriesData) {
                foreach ($seriesData['instances'] ?? [] as $sopUid => $instanceData) {
                    $filePath = $instanceData['path'] ?? null;
                    if ($filePath === null || ! is_file($filePath)) {
                        continue;
                    }

                    try {
                        $tags = $this->parseFullDicomMetadata($filePath);

                        // Asegurar que los UIDs del índice estén presentes
                        if (! isset($tags['0020000D'])) {
                            $tags['0020000D'] = ['vr' => 'UI', 'Value' => [$realStudyUid]];
                        }
                        if (! isset($tags['0020000E'])) {
                            $tags['0020000E'] = ['vr' => 'UI', 'Value' => [$seriesUid]];
                        }
                        if (! isset($tags['00080018'])) {
                            $tags['00080018'] = ['vr' => 'UI', 'Value' => [$sopUid]];
                        }

                        // Asegurar que TransferSyntaxUID (00020010) está presente.
                        // Sin este tag, Cornerstone3D no sabe qué codec usar para decodificar
                        // y trata los bytes comprimidos como raw pixels → pantalla negra.
                        if (! isset($tags['00020010'])) {
                            $ts = $this->getTransferSyntaxFromFile($filePath);
                            $tags['00020010'] = ['vr' => 'UI', 'Value' => [$ts]];
                        }

                        // BulkDataURI para pixel data — apunta al endpoint de frames
                        // que retorna solo los bytes de pixel data (comprimidos o raw).
                        // El VR DEBE coincidir con BitsAllocated: OB para ≤8 bits, OW para 16.
                        // Si se quema 'OW' en una imagen de 8 bits (p.ej. DX "For Presentation"),
                        // Cornerstone interpreta los píxeles como 16 bits, espera el DOBLE de bytes
                        // y truena con "ArrayBufferView not big enough" → visor en negro.
                        $bitsAllocated = (int) ($tags['00280100']['Value'][0] ?? 16);
                        $tags['7FE00010'] = [
                            'vr' => $bitsAllocated <= 8 ? 'OB' : 'OW',
                            'BulkDataURI' => "studies/{$realStudyUid}/series/{$seriesUid}/instances/{$sopUid}/frames/1",
                        ];

                        $allInstances[] = $tags;
                        $processedCount++;
                    } catch (Throwable $e) {
                        Log::warning('Error parseando metadata DICOM', [
                            'file' => $filePath,
                            'error' => $e->getMessage(),
                        ]);

                        // Metadata mínima como fallback
                        $allInstances[] = [
                            '0020000D' => ['vr' => 'UI', 'Value' => [$realStudyUid]],
                            '0020000E' => ['vr' => 'UI', 'Value' => [$seriesUid]],
                            '00080018' => ['vr' => 'UI', 'Value' => [$sopUid]],
                            '00080060' => ['vr' => 'CS', 'Value' => [$seriesData['modality'] ?? 'OT']],
                        ];
                    }
                }
            }
        }

        $metadata = [
            'generated_at' => now()->toIso8601String(),
            'instance_count' => $processedCount,
            'instances' => $allInstances,
        ];

        $json = json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            Log::error('Error codificando metadata DICOM a JSON', [
                'error' => json_last_error_msg(),
                'study_uid' => $studyInstanceUid,
            ]);

            return;
        }
        file_put_contents($metadataPath, $json);

        Log::info("Metadata DICOM generada: {$processedCount} instancias", [
            'study_uid' => $studyInstanceUid,
        ]);
    }

    /**
     * Retorna la ruta absoluta de un archivo .dcm para streaming WADO-RS.
     */
    public function getInstanceFilePath(string $studyInstanceUid, string $seriesUid, string $instanceUid): ?string
    {
        $resolved = $this->resolveStudy($studyInstanceUid);
        $index = $resolved['index'];

        foreach ($index['studies'] ?? [] as $studyData) {
            foreach ($studyData['series'] ?? [] as $sUid => $seriesData) {
                if ($sUid !== $seriesUid) {
                    continue;
                }

                $instancePath = $seriesData['instances'][$instanceUid]['path'] ?? null;
                if ($instancePath !== null && is_file($instancePath)) {
                    return $instancePath;
                }
            }
        }

        return null;
    }

    /**
     * Obtiene las modalidades DICOM reales desde el index.json cacheado.
     * No dispara extracción — solo lee si el cache ya existe.
     *
     * @return string[]|null  Array de modalidades (e.g. ['CT']) o null si no hay cache
     */
    public function getModalitiesFromCache(string $studyInstanceUid): ?array
    {
        try {
            $cacheDir = $this->getCacheDirForUid($studyInstanceUid);
        } catch (RuntimeException) {
            return null;
        }

        $indexPath = "{$cacheDir}/index.json";
        if (! is_file($indexPath)) {
            return null;
        }

        $index = json_decode(file_get_contents($indexPath), true);
        if (! is_array($index) || empty($index['studies'])) {
            return null;
        }

        $modalities = [];
        foreach ($index['studies'] as $studyData) {
            foreach ($studyData['series'] ?? [] as $seriesData) {
                $mod = $seriesData['modality'] ?? 'OT';
                if ($mod !== '' && ! in_array($mod, $modalities, true)) {
                    $modalities[] = $mod;
                }
            }
        }

        return ! empty($modalities) ? $modalities : null;
    }

    /**
     * Obtiene las modalidades DICOM reales, extrayendo si es necesario.
     * Primero intenta el cache; si no existe, resuelve el estudio completo.
     *
     * @return string[]  Array de modalidades, con fallback a ['OT']
     */
    public function getModalities(string $studyInstanceUid): array
    {
        // Intentar cache primero (rápido, sin I/O pesada)
        $cached = $this->getModalitiesFromCache($studyInstanceUid);
        if ($cached !== null) {
            return $cached;
        }

        // Forzar resolución completa (extrae ZIP, parsea DICOM, construye index)
        try {
            $this->resolveStudy($studyInstanceUid);

            // Ahora el cache debería existir
            $cached = $this->getModalitiesFromCache($studyInstanceUid);
            if ($cached !== null) {
                return $cached;
            }
        } catch (Throwable $e) {
            Log::warning('LocalDicomService: no se pudo resolver estudio para modalidad', [
                'uid' => $studyInstanceUid,
                'error' => $e->getMessage(),
            ]);
        }

        return ['OT'];
    }

    /**
     * Verifica si un UID corresponde a un estudio local.
     */
    public static function isLocalUid(string $uid): bool
    {
        return Str::startsWith($uid, ['LOCAL-', 'LEGACY-']);
    }

    // ── Resolución interna ──────────────────────────────────

    private function resolveStoredFileStudy(int $storedFileId, string $syntheticUid): array
    {
        $file = StudyImage::query()->find($storedFileId);
        if (! $file) {
            throw new RuntimeException("StudyImage {$storedFileId} no encontrado.");
        }

        $cacheDir = "{$this->cacheDir}/{$storedFileId}";
        $indexPath = "{$cacheDir}/index.json";

        if (is_file($indexPath)) {
            return [
                'files' => [],
                'index' => json_decode(file_get_contents($indexPath), true) ?: [],
                'study_uid' => $syntheticUid,
            ];
        }
        if (is_file("{$cacheDir}/rechazado.txt")) {
            throw new ZipLimitExceeded(trim((string) file_get_contents("{$cacheDir}/rechazado.txt")) ?: 'El ZIP DICOM se rechazó.');
        }

        $localPath = $this->downloadToTemp($file->disk, (string) $file->zip_path, $storedFileId);
        try {
            $dicomFiles = $this->extractAndIndex($localPath, $cacheDir, $syntheticUid);
        } finally {
            @unlink($localPath);
        }

        return [
            'files' => $dicomFiles,
            'index' => json_decode(file_get_contents($indexPath), true) ?: [],
            'study_uid' => $syntheticUid,
        ];
    }

    private function resolveLegacyStudy(int $legacyId, string $syntheticUid): array
    {
        throw new RuntimeException('Estudios LEGACY no soportados en el sistema.');
        $file = StudyImage::query()->find($legacyId); // inalcanzable (compat)
        if (! $file) {
            throw new RuntimeException("StudyImage {$legacyId} no encontrado.");
        }

        $cacheDir = "{$this->cacheDir}/legacy-{$legacyId}";
        $indexPath = "{$cacheDir}/index.json";

        if (is_file($indexPath)) {
            return [
                'files' => [],
                'index' => json_decode(file_get_contents($indexPath), true) ?: [],
                'study_uid' => $syntheticUid,
            ];
        }

        $localPath = $this->downloadToTemp('public', (string) $file->file_path, "legacy-{$legacyId}");
        $dicomFiles = $this->extractAndIndex($localPath, $cacheDir, $syntheticUid);

        @unlink($localPath);

        return [
            'files' => $dicomFiles,
            'index' => json_decode(file_get_contents($indexPath), true) ?: [],
            'study_uid' => $syntheticUid,
        ];
    }

    // ── Extracción y parsing ────────────────────────────────

    /**
     * Bytes que se pueden descomprimir de un ZIP DICOM: hasta `medios.zip.max_ratio` veces lo que pesa el ZIP (un
     * DICOM real rara vez comprime más de 10 a 1), nunca menos de `min_mb` ni más de `max_expanded_mb`.
     */
    public static function expansionBudget(int $zipBytes): int
    {
        $mb = 1024 * 1024;
        $max = max(1, (int) config('medios.zip.max_expanded_mb', 4096)) * $mb;
        $floor = max(1, (int) config('medios.zip.min_mb', 64)) * $mb;
        $ratio = max(1, (int) config('medios.zip.max_ratio', 20));
        // Demo público: toda la instalación es de visitantes, así que gana el tope menor del demo
        // (demo.publico_limites.zip_max_ratio y zip_max_expanded_mb).
        if (\App\Support\PublicDemo::enabled()) {
            $d = (array) config('demo.publico_limites', []);
            $ratio = min($ratio, max(1, (int) ($d['zip_max_ratio'] ?? 6)));
            $max = min($max, max(1, (int) ($d['zip_max_expanded_mb'] ?? 200)) * $mb);
            $floor = min($floor, $max);
        }

        return min($max, max($floor, $zipBytes * $ratio));
    }

    /** Tope de una sola entrada del ZIP que se lee a memoria (64 MB en el demo público, 256 MB fuera). */
    public static function maxEntryBytes(): int
    {
        $mb = max(1, (int) config('medios.zip.max_entry_mb', 256));
        if (\App\Support\PublicDemo::enabled()) {
            $mb = min($mb, max(1, (int) config('demo.publico_limites.zip_max_entry_mb', 64)));
        }

        return $mb * 1024 * 1024;
    }

    private function downloadToTemp(string $disk, string $path, string|int $identifier): string
    {
        $tempPath = storage_path("app/private/dicom-cache/tmp-{$identifier}.zip");
        $tempDir = dirname($tempPath);

        if (! is_dir($tempDir) && ! mkdir($tempDir, 0775, true) && ! is_dir($tempDir)) {
            throw new RuntimeException("No se pudo crear directorio temporal: {$tempDir}");
        }

        $stream = Storage::disk($disk)->readStream($path);
        if (! is_resource($stream)) {
            throw new RuntimeException("No se pudo leer archivo desde {$disk}:{$path}");
        }

        $out = fopen($tempPath, 'wb');
        if ($out === false) {
            throw new RuntimeException("No se pudo crear archivo temporal: {$tempPath}");
        }

        try {
            stream_copy_to_stream($stream, $out);
        } finally {
            fclose($out);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $tempPath;
    }

    /**
     * @return array<int, string> Lista de archivos DICOM extraídos
     */
    private function extractAndIndex(string $zipPath, string $cacheDir, string $syntheticUid): array
    {
        if (! is_dir($cacheDir) && ! mkdir($cacheDir, 0775, true) && ! is_dir($cacheDir)) {
            throw new RuntimeException("No se pudo crear directorio cache: {$cacheDir}");
        }

        $extractDir = "{$cacheDir}/files";
        if (! is_dir($extractDir) && ! mkdir($extractDir, 0775, true) && ! is_dir($extractDir)) {
            throw new RuntimeException("No se pudo crear directorio de extracción: {$extractDir}");
        }

        // Si es un archivo .dcm individual (no ZIP), copiarlo directamente
        if (! $this->isZipFile($zipPath)) {
            $destPath = "{$extractDir}/single.dcm";
            copy($zipPath, $destPath);
            $dicomFiles = [$destPath];
        } else {
            $zip = new ZipArchive;
            if ($zip->open($zipPath) !== true) {
                throw new RuntimeException('No se pudo abrir el archivo ZIP.');
            }

            // Nada de extractTo: cada entrada sale a un nombre propio y se cuentan los bytes que de verdad se
            // escriben (un ZIP forjado declara poco y trae gigas; revisión de seguridad 2.0, P1). La extensión
            // .dcm se conserva porque findDicomFiles la usa para reconocer DICOM sin preámbulo.
            $budget = new ByteBudget(self::expansionBudget((int) @filesize($zipPath)), 'El ZIP DICOM descomprimido rebasa el tamaño permitido.');
            try {
                ZipExpander::expand($zip, $budget, (int) config('medios.zip.max_entries', 20000), function (int $i, string $name) use ($extractDir) {
                    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

                    return $extractDir.'/e'.$i.(in_array($ext, ['dcm', 'dicom'], true) ? '.'.$ext : '');
                }, $extractDir);
            } catch (ZipLimitExceeded $e) {
                // Marca: el siguiente intento se rechaza sin volver a descomprimir.
                @file_put_contents("{$cacheDir}/rechazado.txt", $e->getMessage());

                throw $e;
            } finally {
                $zip->close();
            }

            $dicomFiles = $this->findDicomFiles($extractDir);
        }

        $index = $this->buildIndex($dicomFiles, $syntheticUid);

        $json = json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        if ($json === false) {
            Log::error('DICOM index json_encode failed', [
                'error' => json_last_error_msg(),
                'cacheDir' => $cacheDir,
                'fileCount' => count($dicomFiles),
            ]);
            $json = json_encode(['synthetic_uid' => $syntheticUid, 'studies' => [], 'created_at' => now()->toIso8601String()]);
        }

        file_put_contents("{$cacheDir}/index.json", $json);

        return $dicomFiles;
    }

    /**
     * @return array<int, string>
     */
    private function findDicomFiles(string $dir): array
    {
        $result = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $path = $file->getPathname();
            if ($this->isDicomFile($path)) {
                $result[] = $path;
            }
        }

        return $result;
    }

    private function isDicomFile(string $absolutePath): bool
    {
        $ext = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION));
        if (in_array($ext, ['dcm', 'dicom'], true)) {
            return true;
        }

        $fh = @fopen($absolutePath, 'rb');
        if ($fh === false) {
            return false;
        }

        try {
            if (fseek($fh, 128) !== 0) {
                return false;
            }

            return fread($fh, 4) === 'DICM';
        } finally {
            fclose($fh);
        }
    }

    private function isZipFile(string $path): bool
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return false;
        }

        try {
            $magic = fread($fh, 4);

            return $magic === "PK\x03\x04";
        } finally {
            fclose($fh);
        }
    }

    /**
     * Construye el índice de estudios/series/instancias parseando tags DICOM básicos.
     */
    private function buildIndex(array $dicomFiles, string $syntheticUid): array
    {
        $studies = [];
        $fallbackStudyUid = $syntheticUid;

        foreach ($dicomFiles as $filePath) {
            try {
                $tags = $this->parseDicomTagsForIndex($filePath);
            } catch (Throwable) {
                $tags = [];
            }

            $studyUid = $tags['StudyInstanceUID'] ?? $fallbackStudyUid;
            $seriesUid = $tags['SeriesInstanceUID'] ?? ($syntheticUid.'.1');
            $sopUid = $tags['SOPInstanceUID'] ?? ($syntheticUid.'.'.md5($filePath));

            if (! isset($studies[$studyUid])) {
                $studies[$studyUid] = [
                    'study_date' => $tags['StudyDate'] ?? '',
                    'description' => $tags['StudyDescription'] ?? 'Estudio Local',
                    'patient_name' => $tags['PatientName'] ?? '',
                    'series' => [],
                ];
            }

            if (! isset($studies[$studyUid]['series'][$seriesUid])) {
                $studies[$studyUid]['series'][$seriesUid] = [
                    'modality' => $tags['Modality'] ?? 'OT',
                    'description' => $tags['SeriesDescription'] ?? '',
                    'series_number' => $tags['SeriesNumber'] ?? '',
                    'instances' => [],
                ];
            }

            $studies[$studyUid]['series'][$seriesUid]['instances'][$sopUid] = [
                'path' => $filePath,
            ];
        }

        return [
            'synthetic_uid' => $syntheticUid,
            'studies' => $studies,
            'created_at' => now()->toIso8601String(),
        ];
    }

    // ── Parser DICOM para índice (básico, rápido) ───────────

    /**
     * Parseo rápido de tags esenciales para el índice (UIDs, Modality, SeriesNumber).
     *
     * @return array<string, string>
     */
    private function parseDicomTagsForIndex(string $filePath): array
    {
        $fh = fopen($filePath, 'rb');
        if ($fh === false) {
            throw new RuntimeException("No se pudo abrir: {$filePath}");
        }

        $result = [];

        try {
            fseek($fh, 128);

            if (fread($fh, 4) !== 'DICM') {
                fseek($fh, 0);
            }

            $neededTags = [
                0x00080018, 0x00080020, 0x00080030, 0x00080060,
                0x00081030, 0x0008103E, 0x00100010,
                0x0020000D, 0x0020000E, 0x00200011,
            ];

            $foundCount = 0;
            $maxBytes = min(filesize($filePath), 65536);

            $this->readDicomElements($fh, $result, $neededTags, $foundCount, $maxBytes, true);
            $this->readDicomElements($fh, $result, $neededTags, $foundCount, $maxBytes, true);

            // Fallback brute-force para UIDs que el parser secuencial no encuentra
            if (empty($result['StudyInstanceUID']) || empty($result['SeriesInstanceUID'])) {
                fseek($fh, 0);
                $this->searchDicomTagsByBruteForce($fh, $result);
            }

        } finally {
            fclose($fh);
        }

        return $result;
    }

    // ── Parser DICOM completo para OHIF ─────────────────────

    /**
     * Parsea TODOS los tags DICOM que OHIF necesita de un archivo .dcm.
     * Usa búsqueda brute-force de patrones de bytes para máxima robustez.
     *
     * Retorna array en formato DICOM+JSON (listo para servir a OHIF).
     *
     * @return array<string, array{vr: string, Value?: array}>
     */
    private function parseFullDicomMetadata(string $filePath): array
    {
        $fh = fopen($filePath, 'rb');
        if ($fh === false) {
            throw new RuntimeException("No se pudo abrir: {$filePath}");
        }

        try {
            $fileSize = filesize($filePath);
            // Leer hasta 256KB — suficiente para todos los tags de header y pixel descriptor
            $readSize = min($fileSize, 262144);
            fseek($fh, 0);
            $data = fread($fh, $readSize);
        } finally {
            fclose($fh);
        }

        if ($data === false || strlen($data) < 136) {
            throw new RuntimeException("Archivo DICOM demasiado pequeño: {$filePath}");
        }

        $result = [];

        // Detectar si el archivo tiene preámbulo DICM
        $hasDicm = substr($data, 128, 4) === 'DICM';

        // 1. Extraer tags principales
        foreach (self::OHIF_REQUIRED_TAGS as $hexTag => [$group, $element, $vr, $name]) {
            $tagPattern = pack('vv', $group, $element);
            $value = $this->findTagValue($data, $tagPattern, $vr, $hasDicm, $group);

            if ($value !== null) {
                $result[$hexTag] = $this->formatDicomJsonTag($vr, $value);
            }
        }

        // 2. Para PET: buscar sub-tags de RadiopharmaceuticalInformationSequence
        //    Los sub-tags aparecen en el binario dentro de la SQ pero se pueden
        //    encontrar por brute-force igual que tags normales.
        $seqItem = [];
        foreach (self::RADIOPHARM_SEQ_TAGS as $hexTag => [$group, $element, $vr, $name]) {
            $tagPattern = pack('vv', $group, $element);
            $value = $this->findTagValue($data, $tagPattern, $vr, $hasDicm, $group);

            if ($value !== null) {
                $seqItem[$hexTag] = $this->formatDicomJsonTag($vr, $value);
            }
        }

        // Si encontramos sub-tags de radiofármaco, construir la secuencia DICOM+JSON
        if (! empty($seqItem)) {
            $result['00540016'] = [
                'vr' => 'SQ',
                'Value' => [$seqItem],
            ];
        }

        return $result;
    }

    /**
     * Busca el valor de un tag DICOM en datos binarios.
     * Maneja tanto Explicit VR como Implicit VR.
     */
    private function findTagValue(string $data, string $tagPattern, string $expectedVr, bool $hasDicm, int $group): ?string
    {
        $dataLen = strlen($data);
        $offset = 0;

        // Para tags del grupo 0002 (File Meta), buscar solo en el meta header
        // Para otros tags, buscar después del meta header
        if ($group === 0x0002) {
            $offset = $hasDicm ? 132 : 0;
        } else {
            $offset = $hasDicm ? 132 : 0;
        }

        // Buscar el tag pattern
        $pos = strpos($data, $tagPattern, $offset);
        if ($pos === false) {
            return null;
        }

        // Podría haber múltiples ocurrencias (ej: dentro de SQ items).
        // Para tags group 0002, tomar la primera.
        // Para otros, preferir la que esté fuera de un SQ (heurística: buscar después de offset 200).
        // Para simplificar, tomamos la primera ocurrencia válida.

        $afterTag = $pos + 4;
        if ($afterTag + 4 > $dataLen) {
            return null;
        }

        // Intentar Explicit VR primero
        $possibleVr = substr($data, $afterTag, 2);

        // Verificar si es un VR válido (2 letras ASCII mayúsculas)
        if (ctype_alpha($possibleVr) && ctype_upper($possibleVr)) {
            // Explicit VR
            $longVrs = ['OB', 'OD', 'OF', 'OL', 'OW', 'SQ', 'UC', 'UN', 'UR', 'UT'];

            if (in_array($possibleVr, $longVrs, true)) {
                // 2 bytes VR + 2 bytes reserved + 4 bytes length
                if ($afterTag + 8 > $dataLen) {
                    return null;
                }
                $length = unpack('V', substr($data, $afterTag + 4, 4))[1];
                $valueStart = $afterTag + 8;
            } else {
                // 2 bytes VR + 2 bytes length
                if ($afterTag + 4 > $dataLen) {
                    return null;
                }
                $length = unpack('v', substr($data, $afterTag + 2, 2))[1];
                $valueStart = $afterTag + 4;
            }

            $actualVr = $possibleVr;
        } else {
            // Implicit VR — 4 bytes length directamente
            if ($afterTag + 4 > $dataLen) {
                return null;
            }
            $length = unpack('V', substr($data, $afterTag, 4))[1];
            $valueStart = $afterTag + 4;
            $actualVr = $expectedVr;
        }

        // Validar longitud
        if ($length === 0 || $length === 0xFFFFFFFF || $length > 16384) {
            return null;
        }

        if ($valueStart + $length > $dataLen) {
            return null;
        }

        $rawValue = substr($data, $valueStart, $length);

        // Para US (unsigned short), retornar como número
        if ($expectedVr === 'US' || $actualVr === 'US') {
            if ($length === 2) {
                return (string) unpack('v', $rawValue)[1];
            }

            return null;
        }

        // Para strings, limpiar null padding
        $cleaned = rtrim($rawValue, "\x00 ");

        // Validar que tags de tipo string contengan solo ASCII imprimible.
        // Esto evita falsos positivos del brute-force (patrón de bytes encontrado
        // dentro de pixel data o secuencias binarias).
        $stringVrs = ['UI', 'SH', 'LO', 'CS', 'DA', 'TM', 'DT', 'DS', 'IS', 'PN', 'AS', 'AE'];
        if (in_array($expectedVr, $stringVrs, true) || in_array($actualVr ?? '', $stringVrs, true)) {
            if ($cleaned !== '' && ! preg_match('/^[\x20-\x7E\\\\]*$/', $cleaned)) {
                return null; // Bytes no-ASCII = falso positivo
            }
        }

        return $cleaned;
    }

    /**
     * Formatea un valor DICOM crudo al formato DICOM+JSON.
     *
     * @return array{vr: string, Value?: array}
     */
    private function formatDicomJsonTag(string $vr, string $value): array
    {
        if ($value === '') {
            return ['vr' => $vr];
        }

        switch ($vr) {
            case 'UI': // Unique Identifier
            case 'SH': // Short String
            case 'LO': // Long String
            case 'CS': // Code String
            case 'DA': // Date
            case 'TM': // Time
            case 'DT': // DateTime
                return ['vr' => $vr, 'Value' => [$value]];

            case 'IS': // Integer String
                return ['vr' => $vr, 'Value' => [(int) trim($value)]];

            case 'DS': // Decimal String (puede tener múltiples valores separados por \)
                $parts = explode('\\', $value);
                $numericParts = array_map(fn (string $v) => (float) trim($v), $parts);

                return ['vr' => $vr, 'Value' => $numericParts];

            case 'US': // Unsigned Short (ya viene como string numérica)
                return ['vr' => $vr, 'Value' => [(int) $value]];

            case 'PN': // Person Name
                return ['vr' => $vr, 'Value' => [['Alphabetic' => $value]]];

            default:
                return ['vr' => $vr, 'Value' => [$value]];
        }
    }

    // ── Helpers de cache ────────────────────────────────────

    /**
     * Determina el directorio de cache para un UID local.
     */
    private function getCacheDirForUid(string $studyInstanceUid): string
    {
        if (Str::startsWith($studyInstanceUid, 'LOCAL-')) {
            $id = Str::after($studyInstanceUid, 'LOCAL-');

            return "{$this->cacheDir}/{$id}";
        }

        if (Str::startsWith($studyInstanceUid, 'LEGACY-')) {
            $id = Str::after($studyInstanceUid, 'LEGACY-');

            return "{$this->cacheDir}/legacy-{$id}";
        }

        throw new RuntimeException("UID no reconocido: {$studyInstanceUid}");
    }

    // ── Parser secuencial para index (rápido) ───────────────

    private function searchDicomTagsByBruteForce($fh, array &$result): void
    {
        $searchTags = [
            "\x20\x00\x0D\x00" => 'StudyInstanceUID',
            "\x20\x00\x0E\x00" => 'SeriesInstanceUID',
            "\x20\x00\x11\x00" => 'SeriesNumber',
            "\x10\x00\x10\x00" => 'PatientName',
            "\x08\x00\x18\x00" => 'SOPInstanceUID',
            "\x08\x00\x60\x00" => 'Modality',
            "\x08\x00\x3E\x10" => 'SeriesDescription',
        ];

        foreach (array_keys($searchTags) as $pattern) {
            if (isset($result[$searchTags[$pattern]])) {
                unset($searchTags[$pattern]);
            }
        }

        if (empty($searchTags)) {
            return;
        }

        fseek($fh, 0);
        $chunk = fread($fh, 16384);
        if ($chunk === false) {
            return;
        }

        // VRs que usan formato corto (2 bytes VR + 2 bytes length)
        $shortVrs = ['UI', 'SH', 'CS', 'IS', 'LO', 'DA', 'TM', 'DS', 'PN', 'AS', 'AE'];

        foreach ($searchTags as $pattern => $name) {
            $pos = strpos($chunk, $pattern);
            if ($pos === false) {
                continue;
            }

            $afterTag = $pos + 4;
            if ($afterTag + 4 > strlen($chunk)) {
                continue;
            }

            $vr = substr($chunk, $afterTag, 2);
            if (in_array($vr, $shortVrs, true)) {
                // Explicit VR corto: VR(2) + length(2) + value
                $length = unpack('v', substr($chunk, $afterTag + 2, 2))[1];
                if ($length > 0 && $length < 128 && $afterTag + 4 + $length <= strlen($chunk)) {
                    $value = rtrim(substr($chunk, $afterTag + 4, $length), "\x00 ");
                    if ($value !== '') {
                        $result[$name] = $value;
                    }
                }
            } elseif (ctype_alpha($vr) && ctype_upper($vr)) {
                // Explicit VR largo: VR(2) + reserved(2) + length(4) + value
                if ($afterTag + 8 > strlen($chunk)) {
                    continue;
                }
                $length = unpack('V', substr($chunk, $afterTag + 4, 4))[1];
                if ($length > 0 && $length < 128 && $afterTag + 8 + $length <= strlen($chunk)) {
                    $value = rtrim(substr($chunk, $afterTag + 8, $length), "\x00 ");
                    if ($value !== '') {
                        $result[$name] = $value;
                    }
                }
            } else {
                // Implicit VR: length(4) + value
                $length = unpack('V', substr($chunk, $afterTag, 4))[1];
                if ($length > 0 && $length < 128 && $afterTag + 4 + $length <= strlen($chunk)) {
                    $value = rtrim(substr($chunk, $afterTag + 4, $length), "\x00 ");
                    if ($value !== '') {
                        $result[$name] = $value;
                    }
                }
            }
        }
    }

    private function readDicomElements(
        $fh,
        array &$result,
        array $neededTags,
        int &$foundCount,
        int $maxBytes,
        bool $explicitVr,
    ): void {
        $tagNames = [
            0x00080018 => 'SOPInstanceUID',
            0x00080020 => 'StudyDate',
            0x00080030 => 'StudyTime',
            0x00080060 => 'Modality',
            0x00081030 => 'StudyDescription',
            0x0008103E => 'SeriesDescription',
            0x00100010 => 'PatientName',
            0x0020000D => 'StudyInstanceUID',
            0x0020000E => 'SeriesInstanceUID',
            0x00200011 => 'SeriesNumber',
        ];

        $longVrs = ['OB', 'OD', 'OF', 'OL', 'OW', 'SQ', 'UC', 'UN', 'UR', 'UT'];

        while (ftell($fh) < $maxBytes && $foundCount < count($neededTags)) {
            $tagBytes = fread($fh, 4);
            if ($tagBytes === false || strlen($tagBytes) < 4) {
                break;
            }

            $group = unpack('v', substr($tagBytes, 0, 2))[1];
            $element = unpack('v', substr($tagBytes, 2, 2))[1];
            $tagKey = ($group << 16) | $element;

            // Stop past group 0x0028 (pixel data)
            if ($group > 0x0028) {
                break;
            }

            if ($explicitVr) {
                $vrBytes = fread($fh, 2);
                if ($vrBytes === false || strlen($vrBytes) < 2) {
                    break;
                }
                $vr = $vrBytes;

                if (in_array($vr, $longVrs, true)) {
                    fread($fh, 2);
                    $lengthBytes = fread($fh, 4);
                    if ($lengthBytes === false || strlen($lengthBytes) < 4) {
                        break;
                    }
                    $length = unpack('V', $lengthBytes)[1];
                } else {
                    $lengthBytes = fread($fh, 2);
                    if ($lengthBytes === false || strlen($lengthBytes) < 2) {
                        break;
                    }
                    $length = unpack('v', $lengthBytes)[1];
                }
            } else {
                $lengthBytes = fread($fh, 4);
                if ($lengthBytes === false || strlen($lengthBytes) < 4) {
                    break;
                }
                $length = unpack('V', $lengthBytes)[1];
            }

            if ($length === 0xFFFFFFFF || $length > 65536) {
                break;
            }

            if (in_array($tagKey, $neededTags, true) && $length > 0 && $length < 1024) {
                $value = fread($fh, $length);
                if ($value !== false) {
                    $cleanValue = rtrim($value, "\x00 ");
                    $name = $tagNames[$tagKey] ?? null;
                    if ($name !== null && $cleanValue !== '') {
                        $result[$name] = $cleanValue;
                        $foundCount++;
                    }
                }
            } elseif ($length > 0) {
                fseek($fh, $length, SEEK_CUR);
            }
        }
    }

    // ── Extracción de pixel data para WADO-RS frames ────────

    /**
     * Extrae los pixel data de un archivo DICOM para servir via WADO-RS /frames/{n}.
     *
     * Para Transfer Syntax comprimidas (JPEG Lossless, JPEG 2000, etc.):
     *   - El tag 7FE0,0010 tiene longitud 0xFFFFFFFF (encapsulado)
     *   - Los datos están en fragments delimitados por Item tags (FFFE,E000)
     *   - Retorna el stream comprimido puro (sin headers DICOM)
     *
     * Para Transfer Syntax sin comprimir (Explicit/Implicit VR Little Endian):
     *   - El tag 7FE0,0010 tiene longitud definida
     *   - Retorna los bytes raw de pixel data
     *
     * @return array{data: string, compressed: bool}|null
     */
    public function getTransferSyntaxFromFile(string $filePath): string
    {
        $fh = fopen($filePath, 'rb');
        if ($fh === false) {
            return '1.2.840.10008.1.2.1'; // Default: Explicit VR Little Endian
        }

        try {
            $header = fread($fh, 512);
            if ($header === false || strlen($header) < 140) {
                return '1.2.840.10008.1.2.1';
            }

            // TransferSyntaxUID tag: (0002,0010) — little-endian: 02 00 10 00
            $tagPattern = "\x02\x00\x10\x00";
            $pos = strpos($header, $tagPattern);
            if ($pos === false) {
                return '1.2.840.10008.1.2.1';
            }

            $afterTag = $pos + 4;
            if ($afterTag + 4 > strlen($header)) {
                return '1.2.840.10008.1.2.1';
            }

            // File Meta siempre usa Explicit VR: VR(2) + length(2)
            $vr = substr($header, $afterTag, 2);
            if ($vr === 'UI') {
                $length = unpack('v', substr($header, $afterTag + 2, 2))[1];
                $valueStart = $afterTag + 4;
            } else {
                // Implicit: 4-byte length
                $length = unpack('V', substr($header, $afterTag, 4))[1];
                $valueStart = $afterTag + 4;
            }

            if ($length > 0 && $length < 100 && ($valueStart + $length) <= strlen($header)) {
                return rtrim(substr($header, $valueStart, $length), "\x00 ");
            }

            return '1.2.840.10008.1.2.1';
        } finally {
            fclose($fh);
        }
    }

    public function extractFramePixelData(string $filePath, int $frameNumber = 1): ?array
    {
        $fh = fopen($filePath, 'rb');
        if ($fh === false) {
            return null;
        }

        try {
            $fileSize = (int) filesize($filePath);

            // Buscar tag PixelData (7FE0,0010) — little-endian: E0 7F 10 00
            $pixelDataTag = "\xE0\x7F\x10\x00";
            $chunkSize = 65536;
            $overlap = 4;
            $offset = 0;
            $prevTail = '';
            $tagPos = null;

            fseek($fh, 0);

            while ($offset < $fileSize) {
                $readSize = min($chunkSize, $fileSize - $offset);
                $chunk = fread($fh, $readSize);
                if ($chunk === false) {
                    return null;
                }

                $searchIn = $prevTail . $chunk;
                $pos = strpos($searchIn, $pixelDataTag);

                if ($pos !== false) {
                    $tagPos = $offset - strlen($prevTail) + $pos;
                    break;
                }

                $prevTail = strlen($chunk) >= $overlap ? substr($chunk, -$overlap) : $chunk;
                $offset += $readSize;
            }

            if ($tagPos === null) {
                return null;
            }

            // Posicionarse después del tag (4 bytes)
            fseek($fh, $tagPos + 4);

            // Determinar VR y longitud
            $nextBytes = fread($fh, 4);
            if ($nextBytes === false || strlen($nextBytes) < 4) {
                return null;
            }

            $possibleVr = substr($nextBytes, 0, 2);
            $isExplicitVr = ($possibleVr === 'OW' || $possibleVr === 'OB');

            if ($isExplicitVr) {
                // Explicit VR: VR(2) + reserved(2) + length(4)
                $lengthBytes = fread($fh, 4);
                if ($lengthBytes === false || strlen($lengthBytes) < 4) {
                    return null;
                }
                $length = unpack('V', $lengthBytes)[1];
            } else {
                // Implicit VR: length(4) ya leído
                $length = unpack('V', $nextBytes)[1];
            }

            // Caso 1: Pixel data con longitud definida (sin comprimir)
            if ($length !== 0xFFFFFFFF && $length > 0) {
                $currentPos = (int) ftell($fh);
                if ($currentPos + $length > $fileSize) {
                    return null;
                }
                // Limitar a 50MB
                if ($length > 52428800) {
                    return null;
                }

                $data = fread($fh, $length);

                return $data !== false ? ['data' => $data, 'compressed' => false] : null;
            }

            // Caso 2: Pixel data encapsulado (comprimido) — length = 0xFFFFFFFF
            if ($length !== 0xFFFFFFFF) {
                return null;
            }

            $itemTag = "\xFE\xFF\x00\xE0";       // Item (FFFE,E000)
            $seqDelimTag = "\xFE\xFF\xDD\xE0";   // Sequence Delimitation (FFFE,E00D)

            // Leer Basic Offset Table (primer Item — puede tener longitud 0)
            $botHeader = fread($fh, 8);
            if ($botHeader === false || strlen($botHeader) < 8) {
                return null;
            }

            if (substr($botHeader, 0, 4) === $itemTag) {
                $botLength = unpack('V', substr($botHeader, 4, 4))[1];
                if ($botLength > 0) {
                    fseek($fh, $botLength, SEEK_CUR);
                }
            }

            // Extraer fragments de pixel data
            $frames = [];
            $currentFrameFragments = [];

            while (ftell($fh) < $fileSize) {
                $header = fread($fh, 8);
                if ($header === false || strlen($header) < 8) {
                    break;
                }

                $tag = substr($header, 0, 4);

                // Fin de la secuencia
                if ($tag === $seqDelimTag) {
                    // Guardar el último frame si tiene fragments
                    if (! empty($currentFrameFragments)) {
                        $frames[] = implode('', $currentFrameFragments);
                    }
                    break;
                }

                if ($tag !== $itemTag) {
                    break;
                }

                $fragLength = unpack('V', substr($header, 4, 4))[1];
                if ($fragLength === 0) {
                    continue;
                }

                // Limitar fragmento individual a 50MB
                if ($fragLength > 52428800) {
                    break;
                }

                $fragData = fread($fh, $fragLength);
                if ($fragData === false) {
                    break;
                }

                // Para single-frame DICOM: todos los fragments forman un solo frame
                // Para multi-frame: cada fragment es un frame (simplificación válida para CR/CT/PT)
                $currentFrameFragments[] = $fragData;
            }

            // Si no recopilamos frames del loop, agrupar todos los fragments como un frame
            if (empty($frames) && ! empty($currentFrameFragments)) {
                $frames[] = implode('', $currentFrameFragments);
            }

            if (empty($frames) || $frameNumber > count($frames)) {
                return null;
            }

            return ['data' => $frames[$frameNumber - 1], 'compressed' => true];

        } finally {
            fclose($fh);
        }
    }
}

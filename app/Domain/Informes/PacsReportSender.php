<?php

namespace App\Domain\Informes;

use App\Models\AuditLog;
use App\Models\FormResponse;
use App\Models\Interpretation;
use App\Models\ReportPacsSend;
use App\Services\InterpretationPdfService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Envía el informe firmado al PACS (cédula 52): PDF encapsulado y, si el servicio tiene plantilla
 * estructurada contestada, el SR (cédula 120). C-STORE con storescu de DCMTK. Cada envío queda en
 * report_pacs_sends y en la bitácora; un fallo no tumba la aprobación, se reintenta desde la pantalla.
 */
class PacsReportSender
{
    public function __construct(private DicomReportBuilder $builder) {}

    public static function enabled(): bool
    {
        return (bool) config('informes.pacs_send.enabled');
    }

    /** Aprobaciones ya programadas en este proceso (el callback de terminación corre en cada petición en las pruebas). */
    private static array $scheduled = [];

    /** Envía después de responder, para no demorar la firma; una sola vez por aprobación. */
    public static function afterResponse(int $interpretationId, ?int $userId): void
    {
        $key = bin2hex(random_bytes(8));
        app()->terminating(function () use ($interpretationId, $userId, $key) {
            if (isset(self::$scheduled[$key])) {
                return;
            }
            self::$scheduled[$key] = true;
            app(self::class)->send(Interpretation::findOrFail($interpretationId), $userId);
        });
    }

    /** @return list<ReportPacsSend> */
    public function send(Interpretation $interpretation, ?int $userId = null): array
    {
        $interpretation->loadMissing(['study.patient', 'studyType', 'approver']);
        $dir = storage_path('app/tmp/informe-pacs-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($dir);
        $sends = [];

        try {
            $pdf = app(InterpretationPdfService::class)->build($interpretation, false)->output();
            $sends[] = $this->attempt($interpretation, 'PDF', fn () => $this->builder->encapsulatedPdf($interpretation, $pdf, $dir), $userId);

            $response = FormResponse::with('definition')
                ->where('study_id', $interpretation->study_id)
                ->where('study_type_id', $interpretation->study_type_id)
                ->whereHas('definition', fn ($q) => $q->where('purpose', 'estructurada'))
                ->latest('id')->first();
            if ($response) {
                $sends[] = $this->attempt($interpretation, 'SR', fn () => $this->builder->structuredReport($response, $dir, $interpretation), $userId);
            }
        } finally {
            File::deleteDirectory($dir);
        }

        return $sends;
    }

    private function attempt(Interpretation $interpretation, string $kind, callable $build, ?int $userId): ReportPacsSend
    {
        $sop = null;
        try {
            [$file, $sop] = $build();
            $this->store($file);
            $status = 'enviado';
            $detail = null;
        } catch (Throwable $e) {
            $status = 'error';
            $detail = mb_substr($e->getMessage(), 0, 1000);
        }

        $send = ReportPacsSend::create([
            'interpretation_id' => $interpretation->id, 'kind' => $kind, 'sop_instance_uid' => $sop,
            'status' => $status, 'detail' => $detail, 'user_id' => $userId,
        ]);
        AuditLog::create([
            'user_id' => $userId,
            'action' => $status === 'enviado' ? 'REPORT_SENT_TO_PACS' : 'REPORT_PACS_SEND_FAILED',
            'description' => "Informe {$kind} de {$interpretation->studyType?->name} al PACS: {$status}.",
            'patient_id' => $interpretation->study?->patient_id,
            'study_id' => $interpretation->study_id,
            'model_type' => Interpretation::class,
            'model_id' => $interpretation->id,
            'new_values' => ['kind' => $kind, 'sop_instance_uid' => $sop, 'status' => $status],
        ]);

        return $send;
    }

    /** C-STORE con storescu. Lanza RuntimeException con la salida de DCMTK si el PACS lo rechaza. */
    private function store(string $file): void
    {
        $c = config('informes.pacs_send');
        $result = Process::timeout((int) $c['timeout'] + 10)->run([
            rtrim((string) config('informes.dcmtk_bin'), '/').'/storescu',
            '-aet', (string) $c['calling_aet'], '-aec', (string) $c['called_aet'],
            '-to', (string) $c['timeout'], '-ta', (string) $c['timeout'],
            (string) $c['host'], (string) $c['port'], $file,
        ]);
        if (! $result->successful()) {
            throw new \RuntimeException('storescu falló: '.mb_substr(trim($result->errorOutput() ?: $result->output()), 0, 500));
        }
    }
}

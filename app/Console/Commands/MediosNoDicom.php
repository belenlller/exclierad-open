<?php

namespace App\Console\Commands;

use App\Domain\Media\NonDicom\Encapsulator;
use App\Domain\Media\NonDicom\NonDicomPublisher;
use App\Domain\Media\NonDicom\ObjectContext;
use App\Models\ClinicalFile;
use App\Models\DicomEncapsulation;
use App\Models\Patient;
use App\Models\Study;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Objetos no DICOM al PACS por integración (cédula 5, docs/NO_DICOM_XDS.md):
 *
 *  --entrada   carpeta donde un sistema externo deja `<nombre>.<pdf|jpg|png|mp4…>` y `<nombre>.json` con
 *              {"study_id": 123, "title": "..."} o {"patient_id": 45, "title": "..."}. El JSON se escribe al
 *              final (es la señal de «listo»). Lo procesado va a `procesados/`, lo fallido a `errores/`
 *              con un `.err` que dice por qué.
 *  --adjuntos  adjuntos de la app ligados a un estudio (expediente y órdenes) que aún no están en el PACS.
 *
 * Salida: solo conteos.
 */
class MediosNoDicom extends Command
{
    protected $signature = 'rad:no-dicom
        {--entrada= : Carpeta de entrada (por omisión MEDIOS_NODICOM_INBOX)}
        {--adjuntos : Envía también los adjuntos de estudios que aún no están en el PACS}
        {--dias=7 : Antigüedad máxima de los adjuntos que se envían con --adjuntos}';

    protected $description = 'Lleva objetos no DICOM (PDF, imagen, video) al PACS como DICOM: carpeta de entrada y adjuntos de estudios';

    private const MIMES = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
        'webp' => 'image/webp', 'gif' => 'image/gif', 'mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'avi' => 'video/x-msvideo',
        'webm' => 'video/webm', 'mpg' => 'video/mpeg', 'mpeg' => 'video/mpeg'];

    public function handle(NonDicomPublisher $publisher): int
    {
        if (! $publisher->ready()) {
            $this->error('Sin destino DICOM para escribir en el PACS (PACS_STORE_HOST).');

            return self::FAILURE;
        }
        $ok = 0;
        $bad = 0;
        $inbox = (string) ($this->option('entrada') ?: config('medios.nondicom.inbox'));
        if ($inbox !== '') {
            [$ok, $bad] = $this->inbox($publisher, rtrim($inbox, '/'));
        }
        $files = 0;
        if ($this->option('adjuntos')) {
            $files = $this->attachments($publisher, (int) $this->option('dias'));
        }
        $this->line("entrada_ok={$ok} entrada_error={$bad} adjuntos={$files}");

        return self::SUCCESS;
    }

    /** @return array{0: int, 1: int} */
    private function inbox(NonDicomPublisher $publisher, string $dir): array
    {
        if (! is_dir($dir)) {
            $this->warn('La carpeta de entrada no existe.');

            return [0, 0];
        }
        File::ensureDirectoryExists($dir.'/procesados');
        File::ensureDirectoryExists($dir.'/errores');
        $ok = 0;
        $bad = 0;
        foreach (glob($dir.'/*.json') ?: [] as $json) {
            $base = substr($json, 0, -5);
            $payload = null;
            foreach (self::MIMES as $ext => $mime) {
                foreach ([$ext, strtoupper($ext)] as $e) {
                    if (is_file($base.'.'.$e)) {
                        $payload = [$base.'.'.$e, $mime];
                        break 2;
                    }
                }
            }
            try {
                if (! $payload) {
                    throw new \RuntimeException('No hay archivo con el mismo nombre que el JSON, o su tipo no se admite.');
                }
                $meta = json_decode((string) file_get_contents($json), true, 8, JSON_THROW_ON_ERROR);
                $title = mb_substr(trim((string) ($meta['title'] ?? '')) ?: 'Documento externo', 0, 64);
                if (! empty($meta['study_id'])) {
                    $ctx = ObjectContext::forStudy(Study::findOrFail((int) $meta['study_id']));
                } elseif (! empty($meta['patient_id'])) {
                    $ctx = ObjectContext::forPatient(Patient::findOrFail(Patient::currentIdFor((int) $meta['patient_id'])));
                } else {
                    throw new \RuntimeException('El JSON debe traer study_id o patient_id.');
                }
                $publisher->publishFile($payload[0], $payload[1], $title, $ctx, 'integracion', null);
                $this->moveTo($dir.'/procesados', [$json, $payload[0]]);
                $ok++;
            } catch (Throwable $e) {
                $this->moveTo($dir.'/errores', array_filter([$json, $payload[0] ?? null]));
                file_put_contents($dir.'/errores/'.basename($base).'.err', mb_substr($e->getMessage(), 0, 500)."\n");
                $bad++;
            }
        }

        return [$ok, $bad];
    }

    private function attachments(NonDicomPublisher $publisher, int $days): int
    {
        $n = 0;
        $done = DicomEncapsulation::whereNotNull('clinical_file_id')->where('status', 'enviado')->pluck('clinical_file_id')->all();
        ClinicalFile::whereNotNull('study_id')->where('created_at', '>=', now()->subDays($days))
            ->whereNotIn('id', $done)->orderBy('id')->get()
            ->filter(fn (ClinicalFile $f) => Encapsulator::kindFor((string) $f->mime) !== null)
            ->each(function (ClinicalFile $f) use ($publisher, &$n) {
                try {
                    $publisher->publishClinicalFile($f, null);
                    $n++;
                } catch (Throwable $e) {
                    $this->warn("adjunto {$f->id}: ".$e->getMessage());
                }
            });

        return $n;
    }

    private function moveTo(string $dir, array $files): void
    {
        foreach ($files as $f) {
            if (is_file($f)) {
                rename($f, $dir.'/'.basename($f));
            }
        }
    }
}

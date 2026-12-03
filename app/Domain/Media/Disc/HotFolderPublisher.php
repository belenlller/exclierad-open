<?php

namespace App\Domain\Media\Disc;

use App\Models\DiscJob;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Adaptador genérico de robot de quemado y etiquetado por CARPETA VIGILADA (numeral 47). Los robots comunes
 * (con su estación de control integrada o aparte) traen un software que vigila una carpeta compartida: toma
 * el trabajo, graba y etiqueta, y deja un archivo de resultado. Contrato (docs/MEDIOS_DISCOS.md §4):
 *
 *   <carpeta>/<TRABAJO>/<ETIQUETA>.ISO   o   <carpeta>/<TRABAJO>/DISCO/...   (según hot_folder_payload)
 *   <carpeta>/<TRABAJO>.JOB              texto CLAVE=VALOR; se escribe al final y de forma atómica
 *   <carpeta>/<TRABAJO>.DON              lo deja el robot al terminar (grabado y etiquetado)
 *   <carpeta>/<TRABAJO>.ERR              lo deja el robot si falla (su contenido es el motivo)
 *
 * El .JOB trae los campos de la etiqueta; un robot que pida otro formato (JDF, JRQ, XML) necesita un
 * traductor de este archivo al suyo.
 */
class HotFolderPublisher implements DiscPublisher
{
    public function name(): string
    {
        return 'carpeta';
    }

    public function wantsIso(): bool
    {
        return config('medios.disc.hot_folder_payload', 'iso') !== 'carpeta';
    }

    public function submit(DiscJob $job, array $built): string
    {
        $base = $this->folder();
        $name = self::jobName($job);
        $dest = $base.'/'.$name;
        File::deleteDirectory($dest);
        File::ensureDirectoryExists($dest);

        if ($this->wantsIso()) {
            $payload = $dest.'/'.$built['label'].'.ISO';
            if (! copy((string) $built['iso'], $payload)) {
                throw new RuntimeException('No se pudo copiar la ISO a la carpeta del robot.');
            }
            $kind = 'IMAGE';
        } else {
            $payload = $dest.'/DISCO';
            if (! File::copyDirectory($built['staging'], $payload)) {
                throw new RuntimeException('No se pudo copiar el disco a la carpeta del robot.');
            }
            $kind = 'DATA';
        }

        $job->loadMissing('patient');
        $lines = [
            'JOB_ID' => $name,
            'COPIES' => (string) max(1, (int) $job->copies),
            'MEDIA' => (int) config('medios.disc.capacity_mb') > 900 ? 'DVD' : 'CD',
            'VOLUME_LABEL' => $built['label'],
            $kind => $payload,
            'LABEL_INSTITUTION' => (string) brand('clinic_name'),
            'LABEL_PATIENT' => (string) ($job->patient?->full_name ?? ''),
            'LABEL_PATIENT_ID' => (string) $job->patient_id,
            'LABEL_DATE' => now()->format('d/m/Y'),
            'LABEL_STUDIES' => (string) count($job->pacs_study_ids ?? []),
        ];
        $text = '';
        foreach ($lines as $k => $v) {
            $text .= $k.'='.str_replace(["\r", "\n"], ' ', $v)."\r\n";
        }
        // Atómico: el robot nunca ve un .JOB a medias.
        $tmp = $base.'/'.$name.'.TMP';
        file_put_contents($tmp, $text);
        rename($tmp, $base.'/'.$name.'.JOB');
        $job->robot_job = $name;

        if ($this->wantsIso()) {
            File::deleteDirectory($built['staging']);
        }

        return DiscJob::AT_ROBOT;
    }

    public function poll(DiscJob $job): ?array
    {
        $base = $this->folder();
        $name = $job->robot_job ?: self::jobName($job);
        if (is_file($base.'/'.$name.'.DON')) {
            return ['status' => DiscJob::BURNED, 'error' => null];
        }
        if (is_file($base.'/'.$name.'.ERR')) {
            $why = trim((string) file_get_contents($base.'/'.$name.'.ERR', length: 2000));

            return ['status' => DiscJob::FAILED, 'error' => 'El robot reportó error'.($why !== '' ? ': '.mb_substr($why, 0, 500) : '.')];
        }

        return null;
    }

    public static function jobName(DiscJob $job): string
    {
        return 'DISCO'.str_pad((string) $job->id, 6, '0', STR_PAD_LEFT);
    }

    private function folder(): string
    {
        $dir = rtrim((string) config('medios.disc.hot_folder'), '/');
        if ($dir === '' || ! is_dir($dir) || ! is_writable($dir)) {
            throw new RuntimeException('La carpeta del robot (MEDIOS_DISC_HOT_FOLDER) no existe o no se puede escribir.');
        }

        return $dir;
    }
}

<?php

namespace App\Domain\Media\NonDicom;

use App\Domain\Media\Dcmtk;
use App\Domain\Media\DicomUid;
use App\Support\ImageGuard;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Lleva un objeto no DICOM al estándar DICOM, ligado al paciente y al estudio (cédula, numeral 5):
 *
 *  - PDF        → Encapsulated PDF Storage (1.2.840.10008.5.1.4.1.1.104.1) con dcmencap/pdf2dcm.
 *  - Imagen     → Secondary Capture (1.2.840.10008.5.1.4.1.1.7) con img2dcm, JPEG sin recomprimir; PNG,
 *                 WebP y GIF pasan antes a JPEG con GD.
 *  - Video      → Video Photographic Image Storage (1.2.840.10008.5.1.4.1.1.77.1.4.1), MPEG-4 AVC/H.264
 *                 High Profile Level 4.1 (1.2.840.10008.1.2.4.102): ffmpeg deja el flujo H.264 y dump2dcm
 *                 arma el objeto con el flujo en un solo fragmento.
 *
 * El original no se toca: se convierte una copia en una carpeta temporal.
 */
class Encapsulator
{
    public const SOP_PDF = '1.2.840.10008.5.1.4.1.1.104.1';

    public const SOP_SC = '1.2.840.10008.5.1.4.1.1.7';

    public const SOP_VIDEO = '1.2.840.10008.5.1.4.1.1.77.1.4.1';

    public const TS_H264 = '1.2.840.10008.1.2.4.102';

    /** Número de serie de los objetos que vienen de fuera de la modalidad (no choca con las de imagen). */
    public const SERIES_NUMBER = 9001;

    public function __construct(private readonly Dcmtk $dcmtk) {}

    public static function kindFor(string $mime): ?string
    {
        $mime = strtolower($mime);

        return match (true) {
            $mime === 'application/pdf' => 'pdf',
            in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true) => 'image',
            str_starts_with($mime, 'video/') => 'video',
            default => null,
        };
    }

    /**
     * @return array{path: string, sop_class_uid: string, sop_instance_uid: string, series_instance_uid: string, modality: string, kind: string}
     */
    public function encapsulate(string $source, string $mime, ObjectContext $ctx, string $title, string $outDir): array
    {
        $kind = self::kindFor($mime) ?? throw new RuntimeException("Tipo de archivo sin equivalente DICOM: {$mime}");
        if (! is_file($source)) {
            throw new RuntimeException('No se encontró el archivo a convertir.');
        }
        @mkdir($outDir, 0770, true);
        $sop = DicomUid::generate();
        $series = DicomUid::generate();
        $out = $outDir.'/'.substr(sha1($sop), 0, 8).'.dcm';
        $title = mb_substr(trim(preg_replace('/[\x00-\x1f]+/u', ' ', $title)) ?: 'Documento', 0, 64);

        $common = [
            ...$ctx->dcmtkKeys(),
            '-k', '0020,000E='.$series,
            '-k', '0008,0018='.$sop,
            '-k', '0020,0011='.self::SERIES_NUMBER,
            '-k', '0020,0013=1',
            '-k', '0008,103E='.mb_substr('No DICOM: '.$title, 0, 64),
            '-k', '0008,0023='.now()->format('Ymd'),
            '-k', '0008,0033='.now()->format('His'),
            '-k', '0008,0070='.mb_substr((string) brand('product'), 0, 64),
        ];

        [$sopClass, $modality] = match ($kind) {
            'pdf' => $this->pdf($source, $out, $title, $common),
            'image' => $this->image($source, $mime, $out, $title, $common),
            'video' => $this->video($source, $out, $title, $ctx, $sop, $series),
        };

        return [
            'path' => $out,
            'sop_class_uid' => $sopClass,
            'sop_instance_uid' => $sop,
            'series_instance_uid' => $series,
            'modality' => $modality,
            'kind' => $kind,
        ];
    }

    private function pdf(string $source, string $out, string $title, array $common): array
    {
        $tool = $this->dcmtk->available('dcmencap') ? 'dcmencap' : 'pdf2dcm';
        $args = $tool === 'dcmencap' ? ['+fp'] : [];
        $this->dcmtk->run($tool, [...$args, '+t', $title, ...$common, '-k', '0008,0060=DOC', $source, $out]);

        return [self::SOP_PDF, 'DOC'];
    }

    private function image(string $source, string $mime, string $out, string $title, array $common): array
    {
        $jpeg = $source;
        $tmp = null;
        if ($mime !== 'image/jpeg') {
            $bytes = (string) file_get_contents($source);
            // La cabecera antes que GD: una imagen que declara demasiados píxeles no se decodifica (ImageGuard).
            $dims = ImageGuard::dimensions($bytes, [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP]);
            if ($dims === null) {
                throw new RuntimeException('La imagen no se pudo leer.');
            }
            if (ImageGuard::exceeds(...$dims)) {
                throw new RuntimeException(ImageGuard::tooLargeMessage());
            }
            $tmp = $jpeg = tempnam(sys_get_temp_dir(), 'nd').'.jpg';
            $img = @imagecreatefromstring($bytes);
            if ($img === false) {
                throw new RuntimeException('La imagen no se pudo leer.');
            }
            // Fondo blanco para las transparencias de PNG/GIF.
            $canvas = imagecreatetruecolor(imagesx($img), imagesy($img));
            imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
            imagecopy($canvas, $img, 0, 0, 0, 0, imagesx($img), imagesy($img));
            imagejpeg($canvas, $jpeg, 92);
        }
        try {
            $this->dcmtk->run('img2dcm', ['-i', 'JPEG', ...$common, '-k', '0008,0060=OT', '-k', '0008,0064=WSD',
                '-k', '0020,4000='.$title, $jpeg, $out]);
        } finally {
            if ($tmp) {
                @unlink($tmp);
            }
        }

        return [self::SOP_SC, 'OT'];
    }

    private function video(string $source, string $out, string $title, ObjectContext $ctx, string $sop, string $series): array
    {
        $ffmpeg = (string) config('medios.ffmpeg');
        $ffprobe = (string) config('medios.ffprobe');
        if (! is_executable($ffmpeg) || ! is_executable($ffprobe)) {
            throw new RuntimeException('Falta ffmpeg en el servidor para convertir video.');
        }
        $h264 = tempnam(sys_get_temp_dir(), 'nd').'.h264';
        $dump = tempnam(sys_get_temp_dir(), 'nd').'.dump';
        try {
            // H.264 High Profile Level 4.1, 4:2:0, máximo 1920x1080 y 30 cuadros por segundo: lo que admite la
            // sintaxis 1.2.840.10008.1.2.4.102. Sin audio (Video Photographic no lo pide).
            $conv = Process::timeout(900)->run([$ffmpeg, '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
                '-i', $source, '-an', '-c:v', 'libx264', '-profile:v', 'high', '-level:v', '4.1', '-pix_fmt', 'yuv420p',
                '-vf', "scale='min(1920,iw)':'min(1080,ih)':force_original_aspect_ratio=decrease,scale=trunc(iw/2)*2:trunc(ih/2)*2,fps='min(30,source_fps)'",
                '-f', 'h264', $h264]);
            if (! $conv->successful() || ! is_file($h264) || filesize($h264) === 0) {
                throw new RuntimeException('El video no se pudo convertir: '.mb_substr(trim($conv->errorOutput()), 0, 200));
            }
            $probe = Process::timeout(120)->run([$ffprobe, '-v', 'error', '-select_streams', 'v:0', '-count_frames',
                '-show_entries', 'stream=width,height,nb_read_frames,r_frame_rate', '-of', 'json', $h264]);
            $stream = json_decode($probe->output(), true)['streams'][0] ?? null;
            if (! $stream) {
                throw new RuntimeException('No se pudo leer el video convertido.');
            }
            [$num, $den] = array_map('intval', explode('/', (string) ($stream['r_frame_rate'] ?? '25/1')) + [1 => 1]);
            $fps = $den > 0 && $num > 0 ? $num / $den : 25;

            $lines = [
                '(0002,0010) UI ['.self::TS_H264.']',
                '(0008,0016) UI ['.self::SOP_VIDEO.']',
                '(0008,0018) UI ['.$sop.']',
                '(0008,0023) DA ['.now()->format('Ymd').']',
                '(0008,0033) TM ['.now()->format('His').']',
                '(0008,0060) CS [XC]',
                '(0008,0070) LO ['.self::dumpText((string) brand('product')).']',
                '(0008,103e) LO ['.self::dumpText('No DICOM: '.$title).']',
                '(0018,0040) IS ['.(int) round($fps).']',
                '(0018,1063) DS ['.round(1000 / $fps, 3).']',
                '(0020,000e) UI ['.$series.']',
                '(0020,0011) IS ['.self::SERIES_NUMBER.']',
                '(0020,0013) IS [1]',
                '(0020,4000) LT ['.self::dumpText($title).']',
                '(0028,0002) US 3',
                '(0028,0004) CS [YBR_PARTIAL_420]',
                '(0028,0006) US 0',
                '(0028,0008) IS ['.max(1, (int) ($stream['nb_read_frames'] ?? 1)).']',
                '(0028,0009) AT (0018,1063)',
                '(0028,0010) US '.(int) $stream['height'],
                '(0028,0011) US '.(int) $stream['width'],
                '(0028,0100) US 8',
                '(0028,0101) US 8',
                '(0028,0102) US 7',
                '(0028,0103) US 0',
                '(7fe0,0010) OB (PixelSequence #=2)',
                '(fffe,e000) pi (no value available)',
                '(fffe,e000) pi ='.$h264,
                '(fffe,e0dd) na (SequenceDelimitationItem)',
            ];
            file_put_contents($dump, implode("\n", $lines)."\n");
            $this->dcmtk->run('dump2dcm', ['-E', $dump, $out]);
            // Paciente y estudio con dcmodify: el mismo camino que los otros tipos, sin escapar a mano en el dump.
            $mods = [];
            foreach (array_chunk($ctx->dcmtkKeys(), 2) as [, $kv]) {
                $mods[] = '-i';
                $mods[] = $kv;
            }
            $this->dcmtk->run('dcmodify', ['-nb', ...$mods, $out]);
        } finally {
            @unlink($h264);
            @unlink($dump);
        }

        return [self::SOP_VIDEO, 'XC'];
    }

    /** Texto para el formato de dcmdump: sin corchetes ni saltos (cerrarían el valor). */
    private static function dumpText(string $s): string
    {
        return mb_substr(trim(str_replace(['[', ']', "\n", "\r", '\\'], ['(', ')', ' ', ' ', '/'], $s)), 0, 64);
    }
}

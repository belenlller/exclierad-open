<?php

namespace App\Support\Informes;

use App\Models\ReportImage;
use App\Models\Study;
use App\Models\User;
use App\Support\ImageGuard;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Imágenes clave del informe (matriz 2, renglón 60).
 *
 * - Entrada: cualquier PNG o JPEG se vuelve a codificar con GD. Así se descartan los metadatos (EXIF,
 *   textos PNG) que podrían traer datos del paciente o del equipo, y lo que no sea una imagen real no
 *   entra. Más de 2400 px por lado se reduce.
 * - En el HTML del informe solo cabe <img src="/informes/imagenes/{id}"> (App\Support\ReportHtml).
 * - Al guardar el informe se quitan las imágenes que no son del estudio (o de los estudios con que se
 *   informa en conjunto); al imprimir se resuelven contra esos mismos estudios.
 */
final class ReportImages
{
    public const SRC_PATTERN = '#^/informes/imagenes/(\d{1,12})$#';

    private const MAX_SIDE = 2400;

    public static function fromUpload(Study $study, User $user, UploadedFile $file, string $source = 'subida'): ReportImage
    {
        return self::store($study, $user, (string) file_get_contents($file->getRealPath()), $source, $file->getClientOriginalName());
    }

    public static function store(Study $study, User $user, string $bytes, string $source, ?string $name = null): ReportImage
    {
        // La cabecera antes que GD: una imagen que declara demasiados píxeles no se decodifica (ImageGuard).
        $dims = ImageGuard::dimensions($bytes, [IMAGETYPE_PNG, IMAGETYPE_JPEG]);
        if ($dims === null) {
            throw ValidationException::withMessages(['image' => 'El archivo no es una imagen PNG o JPEG válida.']);
        }
        if (ImageGuard::exceeds(...$dims)) {
            throw ValidationException::withMessages(['image' => ImageGuard::tooLargeMessage()]);
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw ValidationException::withMessages(['image' => 'El archivo no es una imagen PNG o JPEG válida.']);
        }
        [$w, $h] = [imagesx($image), imagesy($image)];
        if (max($w, $h) > self::MAX_SIDE) {
            $scale = self::MAX_SIDE / max($w, $h);
            $scaled = imagescale($image, max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
            $image = $scaled;
            [$w, $h] = [imagesx($image), imagesy($image)];
        }
        // Las fotos se quedan en JPEG; capturas y cuadros, en PNG (sin pérdida).
        $isJpeg = str_starts_with($bytes, "\xFF\xD8");
        ob_start();
        $isJpeg ? imagejpeg($image, null, 90) : imagepng($image, null, 6);
        $clean = (string) ob_get_clean();

        $disk = config('filesystems.uploads_disk', 'local');
        $path = sprintf('informes/imagenes/%d/%s.%s', $study->id, Str::uuid(), $isJpeg ? 'jpg' : 'png');
        Storage::disk($disk)->put($path, $clean);

        $alt = $name ? Str::limit(trim(pathinfo($name, PATHINFO_FILENAME)), 120, '') : null;

        return ReportImage::create([
            'study_id' => $study->id, 'user_id' => $user->id, 'disk' => $disk, 'path' => $path,
            'mime' => $isJpeg ? 'image/jpeg' : 'image/png', 'size_bytes' => strlen($clean), 'sha256' => hash('sha256', $clean),
            'width' => $w, 'height' => $h, 'alt' => $alt ?: 'Imagen clave', 'source' => $source,
        ]);
    }

    /**
     * Texto del informe listo para guardar: el HTML del editor saneado con lista blanca y solo con
     * imágenes de los estudios dados; el texto llano, tal cual. Un HTML vacío se rechaza.
     */
    public static function cleanForStorage(string $text, array $studyIds): string
    {
        if (! \App\Support\ReportHtml::isHtml($text)) {
            return $text;
        }
        $clean = self::restrictToStudies(\App\Support\ReportHtml::sanitize($text), $studyIds);
        if (trim(strip_tags($clean)) === '' && self::idsIn($clean) === []) {
            throw ValidationException::withMessages(['text' => 'Escribe los hallazgos del informe.']);
        }

        return $clean;
    }

    /** Ids de imagen que trae el HTML del informe. @return list<int> */
    public static function idsIn(string $html): array
    {
        preg_match_all('#<img[^>]*\ssrc="/informes/imagenes/(\d{1,12})"#i', $html, $m);

        return array_values(array_unique(array_map('intval', $m[1])));
    }

    /** Quita del HTML las imágenes que no pertenecen a los estudios dados. */
    public static function restrictToStudies(string $html, array $studyIds): string
    {
        $ids = self::idsIn($html);
        if ($ids === []) {
            return $html;
        }
        $allowed = ReportImage::whereIn('id', $ids)->whereIn('study_id', $studyIds)->pluck('id')->map(fn ($i) => (int) $i)->all();

        return preg_replace_callback('#<img[^>]*\ssrc="/informes/imagenes/(\d{1,12})"[^>]*>#i',
            fn ($m) => in_array((int) $m[1], $allowed, true) ? $m[0] : '', $html);
    }

    /**
     * Para imprimir: cada imagen del informe como data URI (dompdf no lee archivos fuera de la raíz) o
     * como ruta temporal (Word). Las que no son de los estudios dados desaparecen.
     *
     * @param  callable(ReportImage, string): string  $resolver  recibe la imagen y sus bytes; devuelve el src
     */
    public static function resolve(string $html, array $studyIds, callable $resolver): string
    {
        $ids = self::idsIn($html);
        $images = $ids === [] ? collect() : ReportImage::whereIn('id', $ids)->whereIn('study_id', $studyIds)->get()->keyBy('id');

        return preg_replace_callback('#<img([^>]*)\ssrc="/informes/imagenes/(\d{1,12})"([^>]*)>#i', function ($m) use ($images, $resolver) {
            $img = $images->get((int) $m[2]);
            $bytes = $img?->contents();
            if (! $img || $bytes === null) {
                return '';
            }

            return '<img'.$m[1].' src="'.e($resolver($img, $bytes)).'"'.$m[3].'>';
        }, $html);
    }

    public static function dataUri(ReportImage $img, string $bytes): string
    {
        return 'data:'.$img->mime.';base64,'.base64_encode($bytes);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Pacs\Viewer;

use App\Support\ImageGuard;

/**
 * Captura secundaria (Secondary Capture) en escala de grises desde una imagen JPEG o PNG: cuadros de película,
 * series reformateadas en un plano elegido e imágenes digitalizadas sin DICOM. Lleva el paciente y el estudio
 * del DICOM original para que el PACS la archive en el mismo estudio. GD de PHP para los píxeles y `xml2dcm`.
 */
final class SecondaryCaptureWriter
{
    public const MAX_SIDE = 2048;

    public function __construct(private readonly Dcmtk $dcmtk) {}

    /** Captura secundaria MONOCHROME2 de 8 bits desde un JPEG o PNG; devuelve la ruta del DICOM. */
    public function write(array $study, string $bytes, string $series, int $number, string $dir, string $description, int $seriesNumber): string
    {
        // La cabecera antes que GD: una imagen que declara demasiados píxeles no se decodifica (ImageGuard).
        $dims = ImageGuard::dimensions($bytes, [IMAGETYPE_PNG, IMAGETYPE_JPEG]);
        if ($dims === null) {
            throw new ViewerObjectException('Una de las imágenes no se pudo leer (JPEG o PNG).', 422);
        }
        if (ImageGuard::exceeds(...$dims)) {
            throw new ViewerObjectException(ImageGuard::tooLargeMessage(), 422);
        }
        $img = @imagecreatefromstring($bytes);
        if ($img === false) {
            throw new ViewerObjectException('Una de las imágenes no se pudo leer (JPEG o PNG).', 422);
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $scale = min(1.0, self::MAX_SIDE / max($w, $h));
        if ($scale < 1.0) {
            $img = imagescale($img, (int) round($w * $scale), (int) round($h * $scale));
            $w = imagesx($img);
            $h = imagesy($img);
        }
        $pixels = '';
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($img, $x, $y);
                $pixels .= chr((int) round(0.299 * (($c >> 16) & 255) + 0.587 * (($c >> 8) & 255) + 0.114 * ($c & 255)));
            }
        }
        if (strlen($pixels) % 2) {
            $pixels .= "\0";
        }

        $sop = DicomUid::make();
        // ISO_IR 192 (DicomXml lo declara): la captura no pasa por dcmpschk y UTF-8 guarda la identidad sin cambios.
        $x = new DicomXml(DicomCharset::UTF8);
        $r = $x->root();
        $x->el($r, '0008,0016', 'UI', '1.2.840.10008.5.1.4.1.1.7');
        $x->el($r, '0008,0018', 'UI', $sop);
        $x->el($r, '0008,0020', 'DA', $study['study_date'] ?? '');
        $x->el($r, '0008,0030', 'TM', $study['study_time'] ?? '');
        $x->el($r, '0008,0050', 'SH', $study['accession'] ?? '');
        $x->el($r, '0008,0060', 'CS', 'OT');
        $x->el($r, '0008,0064', 'CS', 'WSD');
        $x->el($r, '0008,0090', 'PN', $study['referring'] ?? '');
        $x->el($r, '0008,103e', 'LO', mb_substr($description, 0, 64));
        $x->el($r, '0010,0010', 'PN', $study['patient_name'] ?? '');
        $x->el($r, '0010,0020', 'LO', $study['patient_id'] ?? '');
        $x->el($r, '0010,0030', 'DA', $study['patient_birth_date'] ?? '');
        $x->el($r, '0010,0040', 'CS', $study['patient_sex'] ?? '');
        $x->el($r, '0020,000d', 'UI', $study['study_uid']);
        $x->el($r, '0020,000e', 'UI', $series);
        $x->el($r, '0020,0010', 'SH', $study['study_id'] ?? '');
        $x->el($r, '0020,0011', 'IS', $seriesNumber);
        $x->el($r, '0020,0013', 'IS', $number);
        $x->el($r, '0020,0020', 'CS', '');
        $x->el($r, '0028,0002', 'US', 1);
        $x->el($r, '0028,0004', 'CS', 'MONOCHROME2');
        $x->el($r, '0028,0010', 'US', $h);
        $x->el($r, '0028,0011', 'US', $w);
        $x->el($r, '0028,0100', 'US', 8);
        $x->el($r, '0028,0101', 'US', 8);
        $x->el($r, '0028,0102', 'US', 7);
        $x->el($r, '0028,0103', 'US', 0);
        $px = $x->el($r, '7fe0,0010', 'OB', base64_encode($pixels));
        $px->setAttribute('binary', 'base64');

        $xml = $dir.'/sc-'.$number.'.xml';
        $dcm = $dir.'/'.$sop.'.dcm';
        $x->save($xml);
        $this->dcmtk->mustRun('xml2dcm', [$xml, $dcm]);
        @unlink($xml);

        return $dcm;
    }
}

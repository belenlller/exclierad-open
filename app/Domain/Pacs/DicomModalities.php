<?php

namespace App\Domain\Pacs;

/**
 * Equivalencias entre la modalidad DICOM (0008,0060) y los códigos de modalidad de la app
 * (catálogo `modalities`: TC, RM, RX, US, MG, DO, BX…), y palabras de las descripciones que sirven para
 * distinguir servicios del mismo día. Incluye el código DICOM mismo para catálogos que lo usan (MR, CT).
 */
final class DicomModalities
{
    /** Objetos que no son imagen: no cuentan para comparar modalidades ni para miniaturas. */
    public const NON_IMAGE = ['SR', 'PR', 'KO', 'DOC', 'SC', 'OT', 'REG', 'SEG', 'RTSTRUCT', 'RWV', 'AU', 'ECG', 'PLAN'];

    /** Códigos de la app que son imagen (los demás —LAB, HON, PAQ, SM…— no traen DICOM propio). */
    public const APP_IMAGING = ['TC', 'CT', 'RM', 'MR', 'RX', 'CR', 'DX', 'US', 'MG', 'DO', 'BX'];

    private const MAP = [
        'CT' => ['TC', 'CT', 'BX'],
        'MR' => ['RM', 'MR'],
        'CR' => ['RX', 'CR', 'DX', 'DO'],
        'DX' => ['RX', 'DX', 'CR', 'DO'],
        'DR' => ['RX', 'DX'],
        'RF' => ['RX', 'RF'],
        'XA' => ['RX', 'XA'],
        'PX' => ['RX', 'PX'],
        'IO' => ['RX', 'IO'],
        'US' => ['US', 'BX'],
        'MG' => ['MG', 'BX'],
        'BMD' => ['DO', 'BMD'],
        'NM' => ['NM'],
        'PT' => ['PT'],
    ];

    /** Palabras genéricas que no distinguen un servicio de otro. */
    private const DESCRIPTION_STOP = [
        'RM', 'TC', 'RX', 'US', 'MG', 'USG', 'SIMPLE', 'CONTRASTE', 'CON', 'SIN', 'ESTUDIO', 'DEL', 'LOS', 'LAS',
        'LAT', 'LATERAL', 'IZQUIERDA', 'IZQUIERDO', 'DERECHA', 'DERECHO', 'IZQ', 'DER', 'BILATERAL', 'PROYECCION',
        'PROYECCIONES', 'AXIAL', 'AXI', 'SAG', 'SAGITAL', 'COR', 'CORONAL', 'STIR', 'FLAIR', 'RESONANCIA',
        'MAGNETICA', 'TOMOGRAFIA', 'COMPUTADA', 'RADIOGRAFIA', 'ULTRASONIDO', 'SONOGRAFIA', 'SCOUT', 'LOCALIZER',
        'SURVEY', 'SERIES', 'SERIE', 'IMAGE', 'IMAGEN', 'IMAGENES', 'ROUTINE', 'RUTINA', 'PROTOCOLO', 'FASE',
        'VOL', 'MPR', 'MIP', 'THIN', 'BONE', 'SOFT', 'STANDARD', 'DOSE', 'REPORT', 'REPORTE', 'PATIENT',
        'PROTOCOL', 'DYNAMIC', 'POST', 'PRE', 'GD', 'FS', 'FSE', 'TSE', 'DWI', 'ADC', 'SWI', 'GRE', 'THE', 'AND',
        'FOR', 'WITH', 'PARA', 'POR', 'UNA', 'UNO', 'DOS', 'TRES', 'VISTA', 'VISTAS', 'TAC',
    ];

    /** Términos en inglés frecuentes en los protocolos de las modalidades → término del catálogo. */
    private const SYNONYMS = [
        'KNEE' => 'RODILLA', 'CHEST' => 'TORAX', 'THORAX' => 'TORAX', 'HEAD' => 'CRANEO', 'SKULL' => 'CRANEO',
        'BRAIN' => 'CEREBRO', 'SPINE' => 'COLUMNA', 'LSPINE' => 'LUMBAR', 'CSPINE' => 'CERVICAL',
        'TSPINE' => 'DORSAL', 'THORACIC' => 'DORSAL', 'NECK' => 'CUELLO', 'SHOULDER' => 'HOMBRO', 'HIP' => 'CADERA',
        'ANKLE' => 'TOBILLO', 'FOOT' => 'PIE', 'HAND' => 'MANO', 'WRIST' => 'MUNECA', 'ELBOW' => 'CODO',
        'BREAST' => 'MAMA', 'MAMMO' => 'MAMA', 'LIVER' => 'HIGADO', 'KIDNEY' => 'RENAL', 'KIDNEYS' => 'RENAL',
        'RINON' => 'RENAL', 'RINONES' => 'RENAL', 'PROSTATE' => 'PROSTATA', 'THYROID' => 'TIROIDES',
        'SINUS' => 'SENOS', 'SINUSES' => 'SENOS', 'FEMUR' => 'FEMUR', 'LEG' => 'PIERNA', 'ARM' => 'BRAZO',
        'FOREARM' => 'ANTEBRAZO', 'ABDOMINAL' => 'ABDOMEN', 'PELVIC' => 'PELVIS', 'ORBITS' => 'ORBITAS',
        'HEART' => 'CORAZON', 'CARDIAC' => 'CORAZON', 'CORONARY' => 'CORONARIAS', 'CORONARIO' => 'CORONARIAS',
        'ANGIO' => 'ANGIOTOMOGRAFIA', 'ANGIOTAC' => 'ANGIOTOMOGRAFIA', 'OBSTETRIC' => 'OBSTETRICO',
    ];

    /**
     * Códigos de la app compatibles con las modalidades del DICOM. Vacío si el estudio solo trae objetos
     * que no son imagen (reportes, PDF): entonces no se filtra por modalidad.
     *
     * @param  list<string>  $dicomModalities
     * @return list<string>
     */
    public static function appCodes(array $dicomModalities): array
    {
        $codes = [];
        foreach ($dicomModalities as $m) {
            $m = strtoupper(trim($m));
            if ($m === '' || in_array($m, self::NON_IMAGE, true)) {
                continue;
            }
            foreach (self::MAP[$m] ?? [$m] as $code) {
                $codes[$code] = true;
            }
        }

        return array_keys($codes);
    }

    /**
     * Palabras de una descripción (estudio, series o nombre del servicio) que distinguen la región o el
     * tipo de estudio, ya en español del catálogo.
     *
     * @return list<string>
     */
    public static function descriptionTokens(string $text): array
    {
        $out = [];
        foreach (NameMatcher::tokens($text) as $t) {
            $t = self::SYNONYMS[$t] ?? $t;
            if (strlen($t) >= 3 && ! ctype_digit($t) && ! in_array($t, self::DESCRIPTION_STOP, true)) {
                $out[$t] = true;
            }
        }

        return array_keys($out);
    }
}

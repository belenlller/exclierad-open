<?php

namespace App\Support;

/**
 * Leyenda obligatoria de la red de demostración (PLAN de la red de salud Exclie): pie fijo en cada
 * página y página «Acerca de este demo». Solo existe con DEMO_RED=true; una instalación real no la ve.
 */
final class DemoLegend
{
    public const ABOUT_PATH = '/acerca-del-demo';

    /** Marca de agua y encabezado de todo impreso en demo. */
    public const PDF_WATERMARK = 'DEMOSTRACIÓN: SIN VALIDEZ CLÍNICA NI OFICIAL';

    public static function enabled(): bool
    {
        return (bool) config('demo.red');
    }

    /** Texto de la leyenda (sin HTML). */
    public static function text(): string
    {
        $correo = (string) config('demo.privacy_email');

        return 'Demostración no oficial preparada por Exclie con información tomada de sitios web y fuentes '
            .'públicas del centro. No contiene información privada ni de operaciones reales: todos los pacientes, '
            .'médicos, estudios y resultados son ficticios. Imágenes DICOM de conjuntos públicos de investigación '
            .'(ver créditos). El centro puede pedir que este demo se retire en cualquier momento escribiendo a '
            .$correo.'; se retira el mismo día.';
    }

    /** Créditos DICOM: [['coleccion' => …, 'licencia' => …, 'url' => …], …] desde DEMO_DICOM_CREDITOS. */
    public static function dicomCredits(): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(';', (string) config('demo.dicom_credits')))) as $item) {
            [$coleccion, $licencia, $url] = array_pad(array_map('trim', explode('|', $item)), 3, '');
            if ($coleccion !== '') {
                $out[] = ['coleccion' => $coleccion, 'licencia' => $licencia, 'url' => $url];
            }
        }

        return $out;
    }

    /** @return array<int, string> */
    public static function sources(): array
    {
        return array_values(array_filter(array_map('trim', explode('|', (string) config('demo.sources')))));
    }

    /** Prop de Inertia `demoRed` (null fuera de la red de demostración). */
    public static function shared(): ?array
    {
        if (! self::enabled()) {
            return null;
        }

        return [
            'leyenda' => self::text(),
            'acerca_url' => self::ABOUT_PATH,
            'correo' => (string) config('demo.privacy_email'),
            'curp_simulada' => (bool) config('services.verificamex.simulated'),
        ];
    }
}

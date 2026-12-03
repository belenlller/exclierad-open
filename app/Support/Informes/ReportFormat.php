<?php

namespace App\Support\Informes;

use App\Models\Setting;

/**
 * Formato del informe impreso (matriz 2, renglón 69), editable por quien gestiona catálogos. El
 * membrete (logotipo, nombre, razón social, contacto y datos sanitarios) ya se edita por sede en
 * Configuración; aquí va lo propio del informe: título, tamaño de letra, rótulos de las secciones,
 * si se imprime el cuadro de autoría y una nota final. Lo usan el PDF y el Word por igual.
 */
final class ReportFormat
{
    public const KEY = 'report_format';

    public const DEFAULTS = [
        'title' => 'Reporte de interpretación',
        'body_pt' => 11.5,
        'label_tecnica' => 'Técnica / Procedimiento',
        'label_hallazgos' => 'Hallazgos',
        'label_impresion' => 'Impresión diagnóstica',
        'show_authorship' => true,
        'closing_note' => '',
    ];

    public static function rules(): array
    {
        return [
            'title' => 'required|string|max:80',
            'body_pt' => 'required|numeric|min:9|max:14',
            'label_tecnica' => 'required|string|max:60',
            'label_hallazgos' => 'required|string|max:60',
            'label_impresion' => 'required|string|max:60',
            'show_authorship' => 'required|boolean',
            'closing_note' => 'nullable|string|max:500',
        ];
    }

    /** @return array<string, mixed> */
    public static function get(): array
    {
        $saved = Setting::get(self::KEY);
        $merged = array_merge(self::DEFAULTS, is_array($saved) ? array_intersect_key($saved, self::DEFAULTS) : []);
        $merged['body_pt'] = (float) $merged['body_pt'];
        $merged['show_authorship'] = (bool) $merged['show_authorship'];
        $merged['closing_note'] = (string) ($merged['closing_note'] ?? '');

        return $merged;
    }

    public static function save(array $data): void
    {
        $clean = array_intersect_key($data, self::DEFAULTS);
        $clean['body_pt'] = round((float) $clean['body_pt'], 1);
        $clean['show_authorship'] = (bool) $clean['show_authorship'];
        $clean['closing_note'] = trim((string) ($clean['closing_note'] ?? ''));
        Setting::set(self::KEY, $clean);
    }
}

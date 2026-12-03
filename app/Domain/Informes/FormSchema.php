<?php

namespace App\Domain\Informes;

use App\Models\FormVocabulary;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Reglas del generador de formularios (cédula 138 y 139): qué tipos de campo hay, cómo se valida una
 * definición y cómo se limpia y calcula una respuesta. El servidor recalcula los campos de cálculo: el
 * valor que manda el navegador se ignora.
 */
class FormSchema
{
    public const TYPES = [
        'section' => 'Título de sección',
        'text' => 'Texto corto',
        'textarea' => 'Texto largo',
        'number' => 'Número',
        'calc' => 'Cálculo',
        'select' => 'Lista (vocabulario)',
        'multiselect' => 'Lista de varias opciones',
        'yesno' => 'Sí / No',
        'date' => 'Fecha',
        'anatomy' => 'Mapa anatómico con anotaciones',
    ];

    /** Mapas anatómicos disponibles (dibujos propios en resources/js/Components/Informes/AnatomyMap.vue). */
    public const MAPS = ['cuerpo' => 'Cuerpo, vista frontal', 'mama' => 'Mamas', 'pie' => 'Pies', 'mano' => 'Manos'];

    /** Valida y normaliza la lista de campos de una definición. */
    public static function normalizeFields(array $fields): array
    {
        $fail = fn (string $msg) => throw ValidationException::withMessages(['fields' => $msg]);
        $out = [];
        $keys = [];
        foreach (array_values($fields) as $i => $f) {
            $n = $i + 1;
            $type = $f['type'] ?? '';
            $label = trim((string) ($f['label'] ?? ''));
            $key = (string) ($f['key'] ?? '');
            if (! isset(self::TYPES[$type])) {
                $fail("Campo {$n}: tipo no válido.");
            }
            if ($label === '' || mb_strlen($label) > 191) {
                $fail("Campo {$n}: falta el nombre o es muy largo.");
            }
            if (! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $key)) {
                $fail("Campo {$n}: la clave usa minúsculas, números y guion bajo, y empieza con letra.");
            }
            if (isset($keys[$key])) {
                $fail("Campo {$n}: la clave «{$key}» está repetida.");
            }
            $keys[$key] = $type;
            $clean = ['key' => $key, 'label' => $label, 'type' => $type, 'required' => (bool) ($f['required'] ?? false)];

            if ($type === 'number' || $type === 'calc') {
                $clean['unit'] = mb_substr(trim((string) ($f['unit'] ?? '')), 0, 20) ?: null;
            }
            if ($type === 'number') {
                $clean['min'] = is_numeric($f['min'] ?? null) ? (float) $f['min'] : null;
                $clean['max'] = is_numeric($f['max'] ?? null) ? (float) $f['max'] : null;
            }
            if ($type === 'calc') {
                $expr = trim((string) ($f['expression'] ?? ''));
                try {
                    FormCalculator::assertValid($expr);
                } catch (InvalidArgumentException $e) {
                    $fail("Campo {$n} ({$label}): ".$e->getMessage());
                }
                foreach (FormCalculator::references($expr) as $ref) {
                    if (! in_array($keys[$ref] ?? null, ['number', 'calc'], true)) {
                        $fail("Campo {$n} ({$label}): «{$ref}» debe ser un campo numérico anterior.");
                    }
                }
                $clean['expression'] = $expr;
                $clean['required'] = false;
            }
            if ($type === 'select' || $type === 'multiselect') {
                $clean['vocabulary_id'] = isset($f['vocabulary_id']) && $f['vocabulary_id'] !== '' ? (int) $f['vocabulary_id'] : null;
                $clean['options'] = collect($f['options'] ?? [])
                    ->map(fn ($o) => ['code' => mb_substr(trim((string) ($o['code'] ?? '')), 0, 16), 'label' => mb_substr(trim((string) ($o['label'] ?? '')), 0, 191)])
                    ->filter(fn ($o) => $o['code'] !== '' && $o['label'] !== '')->values()->all();
                if ($clean['vocabulary_id'] && ! FormVocabulary::whereKey($clean['vocabulary_id'])->exists()) {
                    $fail("Campo {$n} ({$label}): el vocabulario no existe.");
                }
                if (! $clean['vocabulary_id'] && ! $clean['options']) {
                    $fail("Campo {$n} ({$label}): elige un vocabulario o escribe opciones.");
                }
            }
            if ($type === 'anatomy') {
                $map = (string) ($f['map'] ?? '');
                if (! isset(self::MAPS[$map])) {
                    $fail("Campo {$n} ({$label}): mapa anatómico no válido.");
                }
                $clean['map'] = $map;
            }
            if ($type === 'section') {
                $clean['required'] = false;
            }
            $out[] = $clean;
        }
        if (! $out) {
            $fail('El formulario necesita al menos un campo.');
        }

        return $out;
    }

    /** Opciones efectivas de un campo de lista: las de su vocabulario o las propias. */
    public static function optionsFor(array $field): array
    {
        if (! empty($field['vocabulary_id'])) {
            return FormVocabulary::whereKey($field['vocabulary_id'])->value('items') ?? [];
        }

        return $field['options'] ?? [];
    }

    /** Esquema de codificación de un campo de lista (para el SR). */
    public static function schemeFor(array $field): string
    {
        if (! empty($field['vocabulary_id'])) {
            return FormVocabulary::whereKey($field['vocabulary_id'])->value('coding_scheme') ?? '99LOCAL';
        }

        return '99LOCAL';
    }

    /** Limpia, valida y calcula una respuesta. Devuelve solo las claves de la definición. */
    public static function cleanResponse(array $fields, array $input): array
    {
        $errors = [];
        $data = [];
        $calc = new FormCalculator;
        foreach ($fields as $f) {
            $k = $f['key'];
            $v = $input[$k] ?? null;
            switch ($f['type']) {
                case 'section':
                    continue 2;
                case 'number':
                    if ($v === null || $v === '') {
                        $v = null;
                    } elseif (! is_numeric($v)) {
                        $errors[$k] = "«{$f['label']}» debe ser un número.";
                    } else {
                        $v = (float) $v;
                        if (($f['min'] ?? null) !== null && $v < $f['min']) {
                            $errors[$k] = "«{$f['label']}» es menor que {$f['min']}.";
                        }
                        if (($f['max'] ?? null) !== null && $v > $f['max']) {
                            $errors[$k] = "«{$f['label']}» es mayor que {$f['max']}.";
                        }
                    }
                    break;
                case 'calc':
                    $v = $calc->evaluate($f['expression'], $data);
                    break;
                case 'select':
                    $codes = array_column(self::optionsFor($f), 'code');
                    $v = ($v === null || $v === '') ? null : (string) $v;
                    if ($v !== null && ! in_array($v, $codes, true)) {
                        $errors[$k] = "«{$f['label']}»: opción no válida.";
                    }
                    break;
                case 'multiselect':
                    $codes = array_column(self::optionsFor($f), 'code');
                    $v = array_values(array_filter(array_map('strval', (array) ($v ?? []))));
                    if (array_diff($v, $codes)) {
                        $errors[$k] = "«{$f['label']}»: opción no válida.";
                    }
                    $v = $v ?: null;
                    break;
                case 'yesno':
                    $v = $v === null || $v === '' ? null : filter_var($v, FILTER_VALIDATE_BOOLEAN);
                    break;
                case 'date':
                    $v = $v ? (string) $v : null;
                    if ($v !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                        $errors[$k] = "«{$f['label']}»: fecha no válida.";
                    }
                    break;
                case 'anatomy':
                    $v = collect((array) ($v ?? []))->take(50)->map(fn ($p) => [
                        'x' => max(0, min(1, round((float) ($p['x'] ?? 0), 4))),
                        'y' => max(0, min(1, round((float) ($p['y'] ?? 0), 4))),
                        'text' => mb_substr(trim((string) ($p['text'] ?? '')), 0, 300),
                    ])->values()->all() ?: null;
                    break;
                default: // text, textarea
                    $v = $v === null ? null : mb_substr(trim((string) $v), 0, $f['type'] === 'text' ? 500 : 10000);
                    $v = $v === '' ? null : $v;
            }
            if (($f['required'] ?? false) && ($v === null || $v === [])) {
                $errors[$k] ??= "«{$f['label']}» es obligatorio.";
            }
            $data[$k] = $v;
        }
        if ($errors) {
            throw ValidationException::withMessages(collect($errors)->mapWithKeys(fn ($m, $k) => ["data.{$k}" => $m])->all());
        }

        return $data;
    }

    /** Respuesta en texto llano, para el reporte y para la ventana de interpretación. */
    public static function toText(array $fields, array $data): string
    {
        $lines = [];
        foreach ($fields as $f) {
            if ($f['type'] === 'section') {
                $lines[] = mb_strtoupper($f['label']);

                continue;
            }
            $v = $data[$f['key']] ?? null;
            if ($v === null || $v === []) {
                continue;
            }
            $lines[] = $f['label'].': '.self::displayValue($f, $v);
        }

        return implode("\n", $lines);
    }

    public static function displayValue(array $f, mixed $v): string
    {
        return match ($f['type']) {
            'number', 'calc' => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.').(! empty($f['unit']) ? ' '.$f['unit'] : ''),
            'select' => collect(self::optionsFor($f))->firstWhere('code', $v)['label'] ?? (string) $v,
            'multiselect' => collect(self::optionsFor($f))->whereIn('code', (array) $v)->pluck('label')->implode(', '),
            'yesno' => $v ? 'Sí' : 'No',
            'anatomy' => collect($v)->values()->map(fn ($p, $i) => ($i + 1).') '.($p['text'] ?: 'marca'))->implode('; '),
            default => (string) $v,
        };
    }
}

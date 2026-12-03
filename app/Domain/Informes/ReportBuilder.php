<?php

namespace App\Domain\Informes;

use App\Models\Interpretation;
use App\Models\Study;
use App\Models\User;
use App\Support\Informes\StudyScope;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Creador de reportes personalizados (cédula 131). El usuario elige la fuente, las columnas, los
 * filtros y hasta dos agrupaciones; aquí no se escribe SQL del usuario: todo sale de listas cerradas
 * y se agrupa en PHP, para que corra igual en MySQL y en SQLite. Respeta el alcance de cada usuario.
 */
class ReportBuilder
{
    public const MAX_ROWS = 10000;

    public const SOURCES = ['estudios' => 'Estudios', 'informes' => 'Informes (interpretaciones)'];

    /** Matriz 2, renglón 65: cómo se grafica un reporte agrupado. */
    public const CHARTS = ['tabla' => 'Solo tabla', 'barras' => 'Barras', 'pastel' => 'Pastel', 'lineas' => 'Líneas'];

    /** Columnas por fuente: clave => etiqueta en español. */
    public const COLUMNS = [
        'estudios' => [
            'fecha' => 'Fecha', 'mes' => 'Mes', 'folio' => 'Folio', 'paciente' => 'Paciente', 'sucursal' => 'Unidad',
            'modalidad' => 'Modalidad', 'servicio' => 'Servicio', 'equipo' => 'Sala o equipo', 'radiologo' => 'Radiólogo asignado',
            'medico_envia' => 'Médico que envía', 'estado' => 'Estado del estudio',
        ],
        'informes' => [
            'fecha' => 'Fecha del estudio', 'mes' => 'Mes', 'folio' => 'Folio', 'paciente' => 'Paciente', 'sucursal' => 'Unidad',
            'modalidad' => 'Modalidad', 'servicio' => 'Servicio', 'equipo' => 'Sala o equipo', 'radiologo' => 'Radiólogo asignado',
            'autor' => 'Autor del informe', 'firmado_por' => 'Firmado por', 'estado_informe' => 'Estado del informe',
            'version' => 'Versión', 'horas_a_firma' => 'Horas del estudio a la firma',
        ],
    ];

    /** Columnas por las que se puede agrupar (las de texto corto, no el paciente ni el folio). */
    public const GROUPABLE = ['fecha', 'mes', 'sucursal', 'modalidad', 'servicio', 'equipo', 'radiologo', 'medico_envia',
        'estado', 'autor', 'firmado_por', 'estado_informe'];

    public static function validateDefinition(array $def): array
    {
        $fail = fn (string $m) => throw ValidationException::withMessages(['definition' => $m]);
        $source = $def['source'] ?? '';
        if (! isset(self::SOURCES[$source])) {
            $fail('Fuente no válida.');
        }
        $allowed = array_keys(self::COLUMNS[$source]);
        $columns = array_values(array_intersect((array) ($def['columns'] ?? []), $allowed));
        $groupBy = array_values(array_intersect((array) ($def['group_by'] ?? []), $allowed, self::GROUPABLE));
        if (count($groupBy) > 2) {
            $fail('Se agrupa por dos columnas como máximo.');
        }
        if (! $columns && ! $groupBy) {
            $fail('Elige al menos una columna o una agrupación.');
        }
        $filters = (array) ($def['filters'] ?? []);

        return [
            'source' => $source,
            'columns' => $columns,
            'group_by' => $groupBy,
            'chart' => isset(self::CHARTS[$def['chart'] ?? '']) ? $def['chart'] : 'tabla',
            'filters' => [
                'from' => $filters['from'] ?? null,
                'to' => $filters['to'] ?? null,
                'modality_id' => isset($filters['modality_id']) && $filters['modality_id'] !== '' ? (int) $filters['modality_id'] : null,
                'radiologist_id' => isset($filters['radiologist_id']) && $filters['radiologist_id'] !== '' ? (int) $filters['radiologist_id'] : null,
                'status' => isset($filters['status']) && $filters['status'] !== '' ? (int) $filters['status'] : null,
            ],
        ];
    }

    /** @return array{headers: array, rows: array, truncated: bool, total: int} */
    public function run(array $def, User $user): array
    {
        $def = self::validateDefinition($def);
        $f = $def['filters'];
        $studies = StudyScope::apply(Study::query(), $user)
            ->when($f['from'], fn ($q, $d) => $q->whereDate('study_date', '>=', $d))
            ->when($f['to'], fn ($q, $d) => $q->whereDate('study_date', '<=', $d))
            ->when($f['radiologist_id'], fn ($q, $r) => $q->where('radiologist_id', $r))
            ->when($f['status'], fn ($q, $s) => $q->where('status', $s))
            ->when($f['modality_id'], fn ($q, $m) => $q->whereHas('studyTypes', fn ($t) => $t->where('modality_id', $m)));

        if ($def['source'] === 'estudios') {
            $models = $studies->with(['patient:id,first_name,paternal_last_name,maternal_last_name', 'branch:id,name',
                'studyTypes:id,name,modality_id', 'studyTypes.modality:id,code', 'equipment:id,name', 'radiologist:id,name', 'doctor:id,name'])
                ->orderByDesc('study_date')->limit(self::MAX_ROWS + 1)->get();
            $records = $models->map(fn (Study $s) => $this->studyRecord($s));
        } else {
            $q = Interpretation::where('kind', 'oficial')->where('is_current', true)
                ->whereIn('study_id', $studies->select('studies.id'))
                ->when($f['modality_id'], fn ($q, $m) => $q->whereHas('studyType', fn ($t) => $t->where('modality_id', $m)));
            if (! $user->can('escribir-interpretacion')) {
                $q->where('status', 11);
            }
            $models = $q->with(['study.patient:id,first_name,paternal_last_name,maternal_last_name', 'study.branch:id,name',
                'study.equipment:id,name', 'study.radiologist:id,name', 'studyType:id,name,modality_id', 'studyType.modality:id,code',
                'user:id,name', 'approver:id,name'])->orderByDesc('id')->limit(self::MAX_ROWS + 1)->get();
            $records = $models->map(fn (Interpretation $i) => $this->interpretationRecord($i));
        }
        $truncated = $records->count() > self::MAX_ROWS;
        $records = $records->take(self::MAX_ROWS);
        $labels = self::COLUMNS[$def['source']];

        if ($def['group_by']) {
            $groups = $records->groupBy(fn ($r) => implode("\u{1F}", array_map(fn ($c) => $r[$c] ?? '', $def['group_by'])))
                ->map(fn (Collection $g, $key) => [...explode("\u{1F}", (string) $key), $g->count()])
                ->sortByDesc(fn ($row) => end($row))->values();

            return [
                'headers' => [...array_map(fn ($c) => $labels[$c], $def['group_by']), 'Cantidad'],
                'rows' => $groups->all(), 'truncated' => $truncated, 'total' => $records->count(),
            ];
        }

        return [
            'headers' => array_map(fn ($c) => $labels[$c], $def['columns']),
            'rows' => $records->map(fn ($r) => array_map(fn ($c) => $r[$c] ?? '', $def['columns']))->values()->all(),
            'truncated' => $truncated, 'total' => $records->count(),
        ];
    }

    private function studyRecord(Study $s): array
    {
        return [
            'fecha' => $s->study_date?->toDateString(), 'mes' => $s->study_date?->format('Y-m'), 'folio' => (string) $s->id,
            'paciente' => $s->patient?->full_name, 'sucursal' => $s->branch?->name,
            'modalidad' => $s->studyTypes->map(fn ($t) => $t->modality?->code)->filter()->unique()->implode(', '),
            'servicio' => $s->studyTypes->pluck('name')->implode(', '), 'equipo' => $s->equipment?->name,
            'radiologo' => $s->radiologist?->name, 'medico_envia' => $s->doctor?->name, 'estado' => $s->status?->label(),
        ];
    }

    private function interpretationRecord(Interpretation $i): array
    {
        $s = $i->study;
        $hours = ($i->approved_at && $s?->study_date) ? round($s->study_date->diffInMinutes($i->approved_at) / 60, 1) : null;

        return [
            'fecha' => $s?->study_date?->toDateString(), 'mes' => $s?->study_date?->format('Y-m'), 'folio' => (string) $i->study_id,
            'paciente' => $s?->patient?->full_name, 'sucursal' => $s?->branch?->name, 'modalidad' => $i->studyType?->modality?->code,
            'servicio' => $i->studyType?->name, 'equipo' => $s?->equipment?->name, 'radiologo' => $s?->radiologist?->name,
            'autor' => $i->user?->name, 'firmado_por' => $i->approver?->name,
            'estado_informe' => (int) $i->status === 11 ? 'Firmado' : 'Borrador', 'version' => (string) $i->version,
            'horas_a_firma' => $hours === null ? '' : (string) $hours,
        ];
    }
}

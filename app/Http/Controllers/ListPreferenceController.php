<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\UserListPreference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Listas de trabajo personalizables por usuario (cédula 114, 118, 135 y 137): qué columnas ve, en qué orden,
 * y filtros guardados con nombre. Cada quien edita solo lo suyo; no cambia lo que otros ven ni lo que el
 * servidor manda (los permisos y el dinero siguen decidiéndose en el servidor).
 */
class ListPreferenceController extends Controller
{
    /** Listas que aceptan preferencias: la lista de trabajo y la bandeja del radiólogo (`interpretaciones`). */
    public const LISTS = ['worklist', 'interpretaciones'];

    /**
     * Filtros que se pueden guardar. La lista de trabajo guarda un rango relativo (`range`) para que sirva
     * cualquier día; la bandeja del radiólogo además puede fijar médico y fechas (`medico_id`, `start_date`,
     * `end_date`), por ejemplo «sin asignar de octubre».
     */
    public const FILTER_KEYS = ['branch_id', 'status', 'search', 'technician_id', 'equipment_id', 'modality_id', 'stage', 'test_state', 'priority', 'range',
        'medico_id', 'start_date', 'end_date'];

    private const MAX_FILTERS = 20;

    /** @return array{columns: ?list<array{key: string, visible: bool}>, saved_filters: list<array{name: string, filters: array}>} */
    public static function forUser(User $user, string $list): array
    {
        $pref = UserListPreference::where('user_id', $user->id)->where('list_key', $list)->first();

        return ['columns' => $pref?->columns, 'saved_filters' => $pref?->saved_filters ?? []];
    }

    public function columns(Request $request, string $list): JsonResponse
    {
        abort_unless(in_array($list, self::LISTS, true), 404);
        $data = $request->validate([
            // null = volver a las columnas por omisión.
            'columns' => 'nullable|array|max:40',
            'columns.*.key' => ['required', 'string', 'regex:/^[a-z_]{1,30}$/'],
            'columns.*.visible' => 'required|boolean',
        ]);
        $columns = $data['columns'] === null ? null : collect($data['columns'])
            ->unique('key')->map(fn ($c) => ['key' => $c['key'], 'visible' => (bool) $c['visible']])->values()->all();
        $this->pref($request->user(), $list)->fill(['columns' => $columns])->save();

        return response()->json(self::forUser($request->user(), $list));
    }

    public function saveFilter(Request $request, string $list): JsonResponse
    {
        abort_unless(in_array($list, self::LISTS, true), 404);
        $data = $request->validate([
            'name' => 'required|string|max:60',
            'filters' => 'required|array',
            'filters.range' => ['nullable', Rule::in(['hoy', 'manana', 'semana', 'mes'])],
            'filters.medico_id' => ['nullable', 'regex:/^(\d{1,10}|sin-asignar)$/'],
            'filters.start_date' => 'nullable|date_format:Y-m-d',
            'filters.end_date' => 'nullable|date_format:Y-m-d',
        ]);
        $pref = $this->pref($request->user(), $list);
        $saved = collect($pref->saved_filters ?? [])->reject(fn ($f) => $f['name'] === trim($data['name']));
        if ($saved->count() >= self::MAX_FILTERS) {
            return response()->json(['error' => 'Máximo '.self::MAX_FILTERS.' filtros guardados por lista.'], 422);
        }
        $filters = collect((array) $request->input('filters'))->only(self::FILTER_KEYS)
            ->map(fn ($v) => is_scalar($v) || $v === null ? $v : null)->filter(fn ($v) => $v !== null && $v !== '')->all();
        $pref->fill(['saved_filters' => $saved->push(['name' => trim($data['name']), 'filters' => $filters])->values()->all()])->save();

        return response()->json(self::forUser($request->user(), $list));
    }

    public function deleteFilter(Request $request, string $list): JsonResponse
    {
        abort_unless(in_array($list, self::LISTS, true), 404);
        $name = (string) $request->validate(['name' => 'required|string|max:60'])['name'];
        $pref = $this->pref($request->user(), $list);
        $pref->fill(['saved_filters' => collect($pref->saved_filters ?? [])->reject(fn ($f) => $f['name'] === $name)->values()->all()])->save();

        return response()->json(self::forUser($request->user(), $list));
    }

    private function pref(User $user, string $list): UserListPreference
    {
        return UserListPreference::firstOrNew(['user_id' => $user->id, 'list_key' => $list]);
    }
}

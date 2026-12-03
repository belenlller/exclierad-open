<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\AuditModules;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Bitácora de solo lectura para el Administrador (PA-09, NOM-024): consulta `audit_log` por fechas,
 * módulo y usuario, paginada. No hay edición ni borrado.
 */
class AuditLogController extends Controller
{
    public function index(Request $request): Response
    {
        $validated = $request->validate([
            'desde' => 'nullable|date',
            'hasta' => 'nullable|date',
            'modulo' => ['nullable', Rule::in(array_keys(AuditModules::MODULES))],
            'usuario' => 'nullable|integer',
            'accion' => 'nullable|string|max:60',
        ]);
        $from = Carbon::parse($validated['desde'] ?? now()->subDays(7))->startOfDay();
        $to = Carbon::parse($validated['hasta'] ?? now())->endOfDay();

        $query = AuditLog::with('user:id,name')
            ->whereBetween('created_at', [$from, $to])
            ->when($validated['modulo'] ?? null, fn ($q, $m) => AuditModules::apply($q, $m))
            ->when($validated['usuario'] ?? null, fn ($q, $u) => $q->where('user_id', $u))
            ->when($validated['accion'] ?? null, fn ($q, $a) => $q->where('action', 'like', '%'.strtoupper($a).'%'))
            ->orderByDesc('id');

        $page = $query->paginate(50)->withQueryString();

        return Inertia::render('AuditLog', [
            'rows' => collect($page->items())->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'at' => $log->created_at?->format('Y-m-d H:i:s'),
                'user' => $log->user?->name ?? 'Sistema',
                'action' => $log->action,
                'module' => AuditModules::labelFor($log->action),
                'description' => $log->description,
                'patient_id' => $log->patient_id,
                'study_id' => $log->study_id,
                'model' => $log->model_type ? class_basename($log->model_type).($log->model_id ? " #{$log->model_id}" : '') : null,
                'old_values' => $log->old_values,
                'new_values' => $log->new_values,
                'ip' => $log->ip_address,
            ])->values(),
            'pagination' => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'total' => $page->total()],
            'filters' => [
                'desde' => $from->toDateString(),
                'hasta' => $to->toDateString(),
                'modulo' => $validated['modulo'] ?? '',
                'usuario' => isset($validated['usuario']) ? (int) $validated['usuario'] : '',
                'accion' => $validated['accion'] ?? '',
            ],
            'modules' => AuditModules::options(),
            'users' => User::orderBy('name')->get(['id', 'name']),
        ]);
    }
}

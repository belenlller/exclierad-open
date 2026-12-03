<?php

namespace App\Http\Controllers;

use App\Domain\Billing\PaymentMethodCatalog;
use App\Domain\Reports\CashCutService;
use App\Domain\Reports\CorteService;
use App\Models\Branch;
use App\Models\CashCut;
use App\Models\Payment;
use App\Models\User;
use App\Support\CajaLetterhead;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Corte de caja por cajero (cada quien ve y cierra el suyo) y CORTE MAESTRO por unidad.
 * Quien tiene `ver-corte-todos` (Admin y Administrativo) ve el de cualquier cajero y el maestro;
 * quien tiene `supervisar-caja` además cierra el de otros y reabre un corte cerrado.
 *
 * Los números salen de App\Domain\Reports\CorteService (el mismo motor del reporte de corte);
 * el cierre, de CashCutService.
 */
class CorteController extends Controller
{
    public function index(Request $request, CorteService $corte, CashCutService $cuts, PaymentMethodCatalog $catalog)
    {
        [$date, $maestro, $target, $branchId] = $this->scope($request);
        $logged = $request->user();
        $supervisor = Gate::allows('supervisar-caja');

        $report = $corte->build(
            $date,
            $date,
            $maestro ? null : $target->id,
            $maestro ? $branchId : null,
            $maestro ? $branchId : $target->branch_id,
        );
        $cut = $maestro ? null : $cuts->find($target->id, $date);

        // Selector: cajeros que cobraron ese día (y uno mismo).
        $cajeros = [];
        if (Gate::allows('ver-corte-todos')) {
            $ids = Payment::query()
                ->whereBetween('created_at', [$date.' 00:00:00', $date.' 23:59:59'])
                ->distinct()->pluck('collected_by')->push($logged->id)->unique();
            $cajeros = User::whereIn('id', $ids)->orderBy('name')->get(['id', 'name'])
                ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->all();
        }

        return Inertia::render('Corte', [
            'fecha' => $date,
            'hoy' => Carbon::today()->toDateString(),
            'esMaestro' => $maestro,
            'puedeVerTodos' => Gate::allows('ver-corte-todos'),
            'esSupervisor' => $supervisor,
            'esAdmin' => Gate::allows('es-admin'),
            'usuarioActual' => $maestro ? 'maestro' : $target->id,
            'usuarioLogueado' => $logged->id,
            'nombreUsuario' => $maestro ? 'Corte maestro' : $target->name,
            'cajeros' => $cajeros,
            'branches' => $logged->seesAllBranches() ? Branch::orderBy('name')->get(['id', 'name']) : [],
            'branchId' => $branchId,
            'report' => $report,
            'corte' => $cut ? $this->cutInfo($cut) : null,
            // Cierres anteriores que un supervisor reabrió (historial del día).
            'reaperturas' => $maestro ? [] : CashCut::query()
                ->with(['closedBy:id,name', 'reopenedBy:id,name'])
                ->where('user_id', $target->id)->whereDate('cut_date', $date)->whereNull('is_current')
                ->orderBy('id')->get()
                ->map(fn (CashCut $c) => [
                    'closed_at' => $c->closed_at?->format('d/m/Y H:i'),
                    'closed_by' => $c->closedBy->name ?? 'Sistema (automático)',
                    'reopened_at' => $c->reopened_at?->format('d/m/Y H:i'),
                    'reopened_by' => $c->reopenedBy->name ?? '—',
                    'reason' => $c->reopen_reason,
                ])->all(),
            'puedeCerrar' => ! $maestro && ! $cut && ($target->id === $logged->id || $supervisor),
            'puedeReabrir' => ! $maestro && $cut !== null && $supervisor,
            'puedeCerrarTodos' => $maestro && $supervisor
                && collect($report['cuts'])->contains(fn ($c) => ! $c['closed']),
            'paymentMethods' => $catalog->options(),
            // Cancelar cobros (detalle fino por cobro en PaymentPolicy::cancel y el servicio).
            'puedeCancelarCobros' => Gate::allows('cobrar') && Gate::allows('editar'),
        ]);
    }

    /** Cierre manual: el cajero cierra el suyo; un supervisor, el de cualquiera o todos los del día. */
    public function close(Request $request, CashCutService $cuts)
    {
        $validated = $request->validate([
            'fecha' => 'required|date_format:Y-m-d|before_or_equal:today',
            'usuario' => ['required', 'regex:/^(\d+|todos)$/'],
        ]);
        $logged = $request->user();
        $date = $validated['fecha'];

        if ($validated['usuario'] === 'todos') {
            abort_unless(Gate::allows('supervisar-caja'), 403, 'Solo un supervisor de caja cierra los cortes de todos.');
            $closed = 0;
            $ids = Payment::whereBetween('created_at', [$date.' 00:00:00', $date.' 23:59:59'])->distinct()->pluck('collected_by');
            foreach ($ids as $id) {
                if (! $cuts->isClosed((int) $id, $date)) {
                    $cuts->close((int) $id, $date, $logged, CashCut::TYPE_MANUAL);
                    $closed++;
                }
            }

            return redirect()->back()->with('success', "Cortes cerrados: {$closed}.");
        }

        $target = User::findOrFail((int) $validated['usuario']);
        abort_unless(
            $target->id === $logged->id || Gate::allows('supervisar-caja'),
            403,
            'Solo puedes cerrar tu propio corte (o ser supervisor de caja).',
        );

        if ($cuts->isClosed($target->id, $date)) {
            return redirect()->back()->with('success', 'Ese corte ya estaba cerrado.');
        }

        $cuts->close($target->id, $date, $logged, CashCut::TYPE_MANUAL);

        return redirect()->back()->with('success', "Corte de {$target->name} del {$date} cerrado.");
    }

    /**
     * Reabre un corte cerrado: solo un supervisor de caja (ruta bajo `can:supervisar-caja`) y con
     * motivo. El cajero vuelve a cobrar y el cierre automático de las 23:59 lo vuelve a cerrar.
     */
    public function reopen(Request $request, CashCutService $cuts)
    {
        $validated = $request->validate([
            'fecha' => 'required|date_format:Y-m-d|before_or_equal:today',
            'usuario' => 'required|integer|exists:users,id',
            'reason' => 'required|string|min:5|max:255',
        ], [
            'reason.required' => 'Escribe el motivo para reabrir el corte.',
            'reason.min' => 'Escribe el motivo para reabrir el corte.',
        ]);

        try {
            $cuts->reopen((int) $validated['usuario'], $validated['fecha'], $request->user(), $validated['reason'], $request->ip());
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->withErrors(['reason' => $e->getMessage()]);
        }

        return redirect()->back()->with('success', 'Corte reabierto: el cajero puede volver a cobrar y el cierre automático lo cerrará de nuevo.');
    }

    /**
     * Hoja del corte del día para imprimir y firmar (la del sistema anterior): por cobro, nota,
     * paciente, servicios, forma de pago y columnas de efectivo, tarjeta, cheque/transferencia y no
     * cobrado; totales, entregado y cambio, bloques del corte y firmas. Mismos filtros y permisos que
     * la pantalla; membrete de la instancia (marca y emisor), nada escrito a mano.
     */
    public function sheet(Request $request, CorteService $corte, CashCutService $cuts)
    {
        [$date, $maestro, $target, $branchId] = $this->scope($request);

        $report = $corte->build(
            $date,
            $date,
            $maestro ? null : $target->id,
            $maestro ? $branchId : null,
            $maestro ? $branchId : $target->branch_id,
        );
        $rows = array_map(fn ($d) => $d + ['cols' => CorteService::sheetColumns($d)], $report['detail']);
        $sum = fn (string $k) => round(array_sum(array_map(fn ($r) => $r['cols'][$k], $rows)), 2);

        return view('corte-hoja', [
            'date' => Carbon::parse($date),
            'who' => $maestro ? 'Corte maestro'.($branchId ? ' · '.Branch::find($branchId)?->name : '') : $target->name,
            'report' => $report,
            'rows' => $rows,
            'sums' => [
                'efectivo' => $sum('efectivo'), 'tarjeta' => $sum('tarjeta'), 'otros_banco' => $sum('otros_banco'),
                'no_cobrado' => $sum('no_cobrado'), 'entregado' => $sum('entregado'),
                'cambio' => round(array_sum(array_column($rows, 'change')), 2),
                'descuento' => round(array_sum(array_column($rows, 'discount')), 2),
            ],
            'cut' => $maestro ? null : $cuts->find($target->id, $date),
            // Impresos v2: membrete de la unidad del corte (o de la instancia) con la identidad fiscal del emisor.
            'doc' => \App\Support\Impresos\PrintBrand::forCaja($maestro ? ($branchId ? Branch::find($branchId) : null) : $target->branch, CajaLetterhead::emisor()),
            'printedBy' => $request->user()->name,
        ]);
    }

    /** Exporta el corte visible (mismos filtros) a CSV con BOM UTF-8 (Excel lo abre directo). */
    public function export(Request $request, CorteService $corte): StreamedResponse
    {
        [$date, $maestro, $target, $branchId] = $this->scope($request);

        $report = $corte->build(
            $date,
            $date,
            $maestro ? null : $target->id,
            $maestro ? $branchId : null,
            $maestro ? $branchId : $target->branch_id,
        );

        $who = $maestro ? 'maestro' : 'cajero'.$target->id;

        return response()->streamDownload(function () use ($corte, $report) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($corte->csvRows($report) as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, "corte_{$who}_{$date}.csv", [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    /**
     * Fecha, cajero y unidad del corte que se pide, ya autorizados.
     *
     * @return array{0:string,1:bool,2:User,3:int|null}
     */
    private function scope(Request $request): array
    {
        $logged = $request->user();
        $puedeVerTodos = Gate::allows('ver-corte-todos');

        $date = (string) $request->query('fecha', '');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > Carbon::today()->toDateString()) {
            $date = Carbon::today()->toDateString();
        }

        $param = $request->query('usuario');
        $maestro = $puedeVerTodos && $param === 'maestro';

        $target = $logged;
        if (! $maestro && $param && $puedeVerTodos) {
            $target = User::find((int) $param) ?? $logged;
        }

        // Corte maestro por unidad: quien no ve todas las unidades queda casado a la suya.
        $branchId = null;
        if ($maestro) {
            $branchId = $logged->seesAllBranches()
                ? ($request->filled('branch_id') ? (int) $request->query('branch_id') : null)
                : $logged->branch_id;
        }

        return [$date, $maestro, $target, $branchId];
    }

    private function cutInfo(CashCut $cut): array
    {
        $cut->loadMissing('closedBy:id,name');

        return [
            'closed_at' => $cut->closed_at?->format('d/m/Y H:i'),
            'close_type' => $cut->close_type,
            'closed_by' => $cut->closedBy->name ?? 'Sistema (automático)',
            'totals' => $cut->totals,
        ];
    }
}

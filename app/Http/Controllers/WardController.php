<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Bed;
use App\Models\CrashCart;
use App\Models\CrashCartCheck;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Gestión de camas y carro rojo (piso/quirófano). */
class WardController extends Controller
{
    public function storeBed(Request $request)
    {
        $validated = $request->validate([
            'branch_id' => 'required|exists:branches,id',
            'name' => 'required|string|max:50',
            'area' => 'required|in:' . implode(',', array_keys(Bed::AREAS)),
        ]);

        Bed::firstOrCreate(
            ['branch_id' => $validated['branch_id'], 'name' => $validated['name']],
            ['area' => $validated['area'], 'status' => 'disponible', 'active' => true],
        );

        return redirect()->back()->with('success', 'Cama registrada.');
    }

    /** Cambiar estado manual (limpieza→disponible, mantenimiento, etc.). */
    public function setBedStatus(Request $request, int $id)
    {
        $bed = Bed::findOrFail($id);
        $validated = $request->validate(['status' => 'required|in:' . implode(',', array_keys(Bed::STATUSES))]);

        if ($bed->status === 'ocupada' && $bed->currentAssignment) {
            return redirect()->back()->withErrors(['error' => 'Libera al paciente desde su procedimiento antes de cambiar el estado.']);
        }

        $bed->update(['status' => $validated['status']]);

        return redirect()->back()->with('success', "Cama {$bed->name}: {$validated['status']}.");
    }

    public function storeCart(Request $request)
    {
        $validated = $request->validate([
            'branch_id' => 'required|exists:branches,id',
            'location' => 'required|string|max:100',
            'seal_number' => 'nullable|string|max:50',
        ]);

        CrashCart::create([...$validated, 'status' => 'sellado', 'active' => true]);

        return redirect()->back()->with('success', 'Carro rojo registrado.');
    }

    /** Revisión diaria del carro rojo: checklist + re-sellado. */
    public function storeCartCheck(Request $request, int $id)
    {
        $cart = CrashCart::findOrFail($id);
        $validated = $request->validate([
            'items' => 'required|array',
            'new_seal_number' => 'nullable|string|max:50',
            'notes' => 'nullable|string',
        ]);

        // Solo ítems canónicos; all_ok si todos marcados ok.
        $items = collect($validated['items'])
            ->only(array_keys(CrashCart::ITEMS))
            ->map(fn ($i) => [
                'ok' => (bool) ($i['ok'] ?? false),
                'lote' => $i['lote'] ?? null,
                'caducidad' => $i['caducidad'] ?? null,
                'nota' => $i['nota'] ?? null,
            ]);
        $allOk = $items->count() === count(CrashCart::ITEMS) && $items->every(fn ($i) => $i['ok']);

        CrashCartCheck::create([
            'crash_cart_id' => $cart->id,
            'checked_by' => Auth::id(),
            'check_date' => Carbon::now(),
            'items' => $items->all(),
            'all_ok' => $allOk,
            'new_seal_number' => $validated['new_seal_number'] ?? null,
            'notes' => $validated['notes'] ?? null,
        ]);

        $cart->update([
            'last_check_at' => Carbon::now(),
            'seal_number' => $validated['new_seal_number'] ?? $cart->seal_number,
            'status' => 'sellado',
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CRASH_CART_CHECK',
            'description' => "Revisión de carro rojo #{$cart->id} ({$cart->location}): "
                . ($allOk ? 'CONFORME' : 'CON FALTANTES'),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', $allOk
            ? 'Revisión registrada: carro conforme y re-sellado.'
            : 'Revisión registrada CON FALTANTES: repón los ítems marcados.');
    }

    /** Búsqueda de códigos CIE (Scout: Meili en prod, database local). */
    public function searchCie(Request $request)
    {
        $q = trim((string) $request->input('q', ''));
        if (strlen($q) < 2) {
            return response()->json([]);
        }

        return response()->json(
            \App\Models\CieCode::search($q)->take(10)->get()
                ->map(fn ($c) => ['code' => $c->code, 'title' => $c->title]),
        );
    }
}

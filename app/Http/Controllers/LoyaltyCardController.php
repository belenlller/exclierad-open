<?php

namespace App\Http\Controllers;

use App\Domain\Loyalty\Services\LoyaltyService;
use App\Models\AuditLog;
use App\Models\LoyaltyCard;
use App\Models\LoyaltyPointMovement;
use App\Models\Patient;
use App\Support\Code128;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use RuntimeException;

/**
 * /tarjetas — administración de la tarjeta de cliente frecuente.
 *
 * Buscar por nombre o número de expediente, ver el estado de cuenta, ajustar a mano (tope de
 * ±500 y motivo obligatorio; solo `ajustar-puntos`), reversar un movimiento, imprimir la tarjeta
 * CR-80 con el código de barras del expediente y marcarla como impresa. El alta es implícita:
 * la tarjeta nace con su primer movimiento o al imprimirla.
 */
class LoyaltyCardController extends Controller
{
    public function index(Request $request, LoyaltyService $loyalty)
    {
        $q = trim((string) $request->query('q', ''));

        $cards = LoyaltyCard::query()
            ->with('patient:id,first_name,paternal_last_name,maternal_last_name')
            ->when($q !== '', fn ($query) => $query->whereHas('patient', fn ($p) => $this->matchPatient($p, $q)))
            ->orderByDesc('id')
            ->limit(100)
            ->get();
        $balances = $loyalty->balancesFor($cards->pluck('patient_id')->all());

        // Pacientes sin tarjeta que coinciden con la búsqueda (alta implícita al primer movimiento).
        $withoutCard = $q === '' ? collect() : Patient::query()
            ->where(fn ($p) => $this->matchPatient($p, $q))
            ->whereDoesntHave('loyaltyCard')
            ->orderBy('paternal_last_name')
            ->limit(20)
            ->get(['id', 'first_name', 'paternal_last_name', 'maternal_last_name']);

        $selected = null;
        if ($request->filled('patient')) {
            $patient = Patient::findOrFail((int) $request->query('patient'));
            AuditLog::create([
                'user_id' => $request->user()->id,
                'action' => 'LOYALTY_STATEMENT_VIEW',
                'patient_id' => $patient->id,
                'description' => "Consulta del estado de cuenta de puntos del expediente #{$patient->id}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
            $selected = ['patient' => ['id' => $patient->id, 'name' => $patient->fullName]] + $loyalty->statementFor($patient);
        }

        return Inertia::render('Tarjetas', [
            'q' => $q,
            'cards' => $cards->map(fn (LoyaltyCard $c) => [
                'id' => $c->id,
                'patient_id' => $c->patient_id,
                'patient' => $c->patient?->fullName ?? '—',
                'balance' => $balances[$c->patient_id] ?? 0.0,
                'active' => $c->active,
                'issued_on' => $c->issued_on?->toDateString(),
                'printed_at' => $c->printed_at?->format('Y-m-d H:i'),
            ])->all(),
            'withoutCard' => $withoutCard->map(fn ($p) => ['id' => $p->id, 'name' => $p->fullName])->all(),
            'selected' => $selected,
            'canAdjust' => Gate::allows('ajustar-puntos'),
            'maxAdjustment' => LoyaltyService::MAX_MANUAL_ADJUSTMENT,
        ]);
    }

    /** Ajuste manual: tope ±500, motivo obligatorio, nunca saldo negativo. */
    public function adjust(Request $request, Patient $patient, LoyaltyService $loyalty)
    {
        $max = LoyaltyService::MAX_MANUAL_ADJUSTMENT;
        $validated = $request->validate([
            'points' => ['required', 'numeric', 'not_in:0', "between:-{$max},{$max}"],
            'reason' => 'required|string|max:255',
        ], [
            'points.between' => "Un ajuste manual no puede pasar de {$max} puntos.",
            'reason.required' => 'El ajuste manual necesita un motivo.',
        ]);

        try {
            $loyalty->adjust($patient, (float) $validated['points'], $validated['reason']);
        } catch (RuntimeException $e) {
            return redirect()->back()->withErrors(['points' => $e->getMessage()]);
        }

        return redirect()->back()->with('success', 'Ajuste registrado en el estado de cuenta.');
    }

    /** Reverso de un movimiento (nunca se borra). */
    public function reverse(Request $request, LoyaltyPointMovement $movement, LoyaltyService $loyalty)
    {
        $validated = $request->validate(['reason' => 'required|string|max:255']);

        try {
            $loyalty->reverse($movement, $validated['reason']);
        } catch (RuntimeException $e) {
            return redirect()->back()->withErrors(['reason' => $e->getMessage()]);
        }

        return redirect()->back()->with('success', 'Movimiento reversado.');
    }

    /** Marca la tarjeta como impresa (alta implícita si aún no existe). */
    public function markPrinted(Patient $patient, LoyaltyService $loyalty)
    {
        $loyalty->markPrinted($loyalty->ensureCard($patient, 'tarjetas'));

        return redirect()->back()->with('success', 'Tarjeta marcada como impresa.');
    }

    /** Tarjeta imprimible CR-80 (85.6 × 54 mm) con la marca y el código de barras del expediente. */
    public function print(Request $request, Patient $patient, LoyaltyService $loyalty)
    {
        $card = $loyalty->ensureCard($patient, 'tarjetas');

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'LOYALTY_CARD_PRINT_VIEW',
            'patient_id' => $patient->id,
            'model_type' => LoyaltyCard::class,
            'model_id' => $card->id,
            'description' => "Vista de impresión de la tarjeta de cliente frecuente del expediente #{$patient->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        // El código lleva el número de expediente a 6 dígitos (par → Code 128 C, más compacto); al
        // leerlo, /tarjetas lo busca como número de expediente.
        $code = str_pad((string) $patient->id, 6, '0', STR_PAD_LEFT);

        return view('loyalty-card', [
            'patient' => $patient,
            'card' => $card,
            'expediente' => (string) $patient->id,
            'code' => $code,
            'barcode' => Code128::svg($code, 24), // alto bajo = barras más anchas en los 10 mm de la tarjeta
        ]);
    }

    /** Coincidencia por número de expediente (exacto) o por nombre (parametrizado). */
    private function matchPatient($query, string $q): void
    {
        $digits = ltrim($q, '#');
        if (ctype_digit($digits)) {
            $query->where('id', (int) $digits);

            return;
        }
        // Nombre en cualquier orden y sin acentos (BM-01).
        \App\Support\PatientSearch::apply($query, $q, \App\Support\PatientSearch::NAME_COLUMNS, 'patients');
    }
}

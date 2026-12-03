<?php

namespace App\Http\Controllers;

use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Services\FacturapiClient;
use App\Domain\Billing\Services\InvoiceService;
use App\Domain\Billing\SatCatalog;
use App\Enums\PaymentMethod;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Payer;
use App\Models\Payment;
use App\Models\Study;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class InvoiceController extends Controller
{
    public function __construct(private InvoiceService $invoices) {}

    /** Listado de facturas emitidas. */
    public function index(Request $request)
    {
        $invoices = Invoice::with(['client:id,legal_name,tax_id', 'payer:id,name', 'emisor:id,name'])
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('type'), fn ($q, $t) => $q->where('type', $t))
            ->latest()
            ->paginate(30)
            ->withQueryString();

        return Inertia::render('Invoices', [
            'invoices' => $invoices,
            'filters' => $request->only(['status', 'type']),
            'payers' => Payer::where('active', true)->orderBy('name')->get(['id', 'name']),
            // Formas del catálogo (nombre visible); la concentradora usa las elegibles a mano.
            'paymentMethods' => array_values(array_filter(
                app(\App\Domain\Billing\PaymentMethodCatalog::class)->options(),
                fn ($m) => $m['selectable'],
            )),
            'regimes' => SatCatalog::regimes(),
            'cfdiUses' => SatCatalog::cfdiUses(),
            'cancelMotives' => SatCatalog::cancelMotives(),
        ]);
    }

    /** FLUJO A — Factura normal de un cobro existente. */
    public function storeNormal(Request $request)
    {
        $validated = $request->validate([
            'payment_id' => 'required|exists:payments,id',
        ]);
        $client = $this->resolveClient($request);
        $payment = Payment::findOrFail($validated['payment_id']);

        try {
            $invoice = $this->invoices->createNormalInvoice($payment, $client, Auth::user());
        } catch (BillingException $e) {
            return back()->withErrors(['factura' => $e->getMessage()]);
        }

        return back()->with('success', "CFDI timbrado. Folio fiscal {$invoice->uuid}.");
    }

    /** Estudios PENDIENTES de pago de una dependencia, en un rango de fechas (para la concentradora). */
    public function pendingByPayer(Request $request)
    {
        $validated = $request->validate([
            'payer_id' => 'required|exists:payers,id',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
        ]);

        $studies = Study::query()
            ->where('payer_id', $validated['payer_id'])
            ->whereDoesntHave('payments') // pendiente = sin pago (verdad del cobro)
            ->when($validated['start_date'] ?? null, fn ($q, $d) => $q->whereDate('study_date', '>=', $d))
            ->when($validated['end_date'] ?? null, fn ($q, $d) => $q->whereDate('study_date', '<=', $d))
            ->with(['patient:id,first_name,paternal_last_name,maternal_last_name', 'costs.studyType:id,name'])
            ->orderBy('study_date')
            ->limit(500)
            ->get()
            ->map(function (Study $s) {
                $amount = (float) $s->costs->sum('price');

                return [
                    'id' => $s->id,
                    'study_date' => $s->study_date,
                    'patient' => $s->patient?->full_name,
                    'services' => $s->costs->map(fn ($c) => $c->studyType?->name)->filter()->values(),
                    'amount' => round($amount, 2),
                ];
            });

        return response()->json(['studies' => $studies, 'total' => round($studies->sum('amount'), 2)]);
    }

    /** FLUJO B — Factura concentradora de una dependencia. */
    public function storeConcentradora(Request $request)
    {
        $validated = $request->validate([
            'payer_id' => 'required|exists:payers,id',
            'study_ids' => 'required|array|min:1',
            'study_ids.*' => 'integer|exists:studies,id',
            'payment_method' => 'required|string',
            'notes' => 'nullable|string|max:500',
        ]);
        $client = $this->resolveClient($request);

        try {
            $invoice = $this->invoices->createConcentradora(
                (int) $validated['payer_id'],
                $validated['study_ids'],
                $client,
                $validated['payment_method'],
                Auth::user(),
                $validated['notes'] ?? null,
            );
        } catch (BillingException $e) {
            return back()->withErrors(['factura' => $e->getMessage()]);
        }

        // El cobro ya quedó firme (estudios pagados). El timbrado pudo quedar pendiente si
        // Facturapi no está configurado: lo informamos sin fingir un folio fiscal inexistente.
        if ($invoice->status === \App\Models\Invoice::STATUS_STAMPED) {
            return back()->with('success', "Factura concentradora timbrada. Folio fiscal {$invoice->uuid}.");
        }

        return back()->with('success', 'Cobro de dependencia registrado: los estudios quedaron pagados. El timbrado CFDI quedó pendiente (revisa la configuración de Facturapi) y se puede reintentar.');
    }

    /** Cobros de PÚBLICO EN GENERAL, pagados y SIN factura, de un día (para la factura global). */
    public function globalPending(Request $request)
    {
        $validated = $request->validate([
            'date' => 'nullable|date',
            'branch_id' => 'nullable|exists:branches,id',
        ]);
        $date = $validated['date'] ?? now()->toDateString();
        $publico = Payer::where('name', 'like', '%Público en General%')->first();
        if (! $publico) {
            return response()->json(['payments' => [], 'total' => 0]);
        }

        $payments = Payment::query()
            ->active()
            ->whereDate('created_at', $date)
            ->whereHas('studies', fn ($q) => $q->where('payer_id', $publico->id))
            ->whereDoesntHave('invoices', fn ($q) => $q->where('status', Invoice::STATUS_STAMPED))
            ->when($validated['branch_id'] ?? null, fn ($q, $b) => $q->where('branch_id', $b))
            ->with([
                'studies.patient:id,first_name,paternal_last_name,maternal_last_name',
                'categories.studyType:id,name',
                'branch:id,name',
            ])
            ->orderBy('id')
            ->limit(500)
            ->get()
            ->map(function (Payment $p) {
                $subtotal = (float) $p->categories->sum('amount');

                return [
                    'id' => $p->id,
                    'patient' => optional($p->studies->first())->patient?->full_name,
                    'branch' => $p->branch?->name,
                    'services' => $p->categories->map(fn ($c) => $c->studyType?->name)->filter()->values(),
                    'total' => round($subtotal * 1.16, 2),
                ];
            });

        return response()->json(['payments' => $payments, 'total' => round($payments->sum('total'), 2)]);
    }

    /** FLUJO C — Timbra la factura global de Público en General de los cobros seleccionados. */
    public function storeGlobal(Request $request)
    {
        $validated = $request->validate([
            'payment_ids' => 'required|array|min:1',
            'payment_ids.*' => 'integer|exists:payments,id',
            'date' => 'required|date',
        ]);

        try {
            $invoice = $this->invoices->createGlobal(
                $validated['payment_ids'],
                \Carbon\Carbon::parse($validated['date']),
                Auth::user(),
            );
        } catch (BillingException $e) {
            return back()->withErrors(['factura' => $e->getMessage()]);
        }

        if ($invoice->status === Invoice::STATUS_STAMPED) {
            return back()->with('success', "Factura global timbrada ({$invoice->payments()->count()} cobro(s)). Folio fiscal {$invoice->uuid}.");
        }

        return back()->withErrors(['factura' => $invoice->last_error ?: 'No se pudo timbrar la factura global.']);
    }

    /** Cancela un CFDI ante el SAT. */
    public function cancel(Request $request, Invoice $invoice)
    {
        $validated = $request->validate([
            'motive' => 'required|in:01,02,03,04',
            'substitution' => 'nullable|string',
        ]);

        try {
            $this->invoices->cancel($invoice, $validated['motive'], Auth::user(), $validated['substitution'] ?? null);
        } catch (BillingException $e) {
            return back()->withErrors(['factura' => $e->getMessage()]);
        }

        return back()->with('success', 'CFDI cancelado ante el SAT.');
    }

    public function downloadPdf(Invoice $invoice, FacturapiClient $facturapi)
    {
        return $this->download($invoice, 'pdf', 'application/pdf', $facturapi);
    }

    public function downloadXml(Invoice $invoice, FacturapiClient $facturapi)
    {
        return $this->download($invoice, 'xml', 'application/xml', $facturapi);
    }

    private function download(Invoice $invoice, string $ext, string $mime, FacturapiClient $facturapi)
    {
        $disk = config('filesystems.uploads_disk', 'local');
        $path = $ext === 'pdf' ? $invoice->pdf_path : $invoice->xml_path;

        if ($path && Storage::disk($disk)->exists($path)) {
            $contents = Storage::disk($disk)->get($path);
        } elseif ($invoice->facturapi_invoice_id) {
            $contents = $ext === 'pdf'
                ? $facturapi->downloadInvoicePdf($invoice->facturapi_invoice_id)
                : $facturapi->downloadInvoiceXml($invoice->facturapi_invoice_id);
        } else {
            abort(404);
        }

        return response($contents, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'attachment; filename="CFDI-'.($invoice->uuid ?? $invoice->id).".{$ext}\"",
        ]);
    }

    /** Reenvía el CFDI por correo (vía Facturapi). */
    public function email(Invoice $invoice, FacturapiClient $facturapi)
    {
        if (! $invoice->facturapi_invoice_id) {
            return back()->withErrors(['factura' => 'La factura no está timbrada.']);
        }
        $facturapi->sendInvoiceByEmail($invoice->facturapi_invoice_id, $invoice->client?->email);

        return back()->with('success', 'CFDI enviado por correo.');
    }

    /**
     * Resuelve el cliente: existente (client_id) o nuevo (datos fiscales). Si cliente=paciente,
     * el frontend ya prellenó; aquí solo se crea/recupera el receptor fiscal.
     */
    private function resolveClient(Request $request): Client
    {
        if ($request->filled('client_id')) {
            return Client::findOrFail($request->integer('client_id'));
        }

        $data = $request->validate([
            'client.legal_name' => 'required|string|max:255',
            'client.tax_id' => 'required|string|max:13',
            'client.tax_system' => 'required|string|max:8',
            'client.zip' => 'required|string|size:5',
            'client.email' => 'nullable|email|max:255',
            'client.default_cfdi_use' => 'required|string|max:8',
            'client.patient_id' => 'nullable|exists:patients,id',
            'client.payer_id' => 'nullable|exists:payers,id',
        ])['client'];
        $data['created_by'] = Auth::id();

        return Client::create($data);
    }
}

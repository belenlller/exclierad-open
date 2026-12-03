<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialEntry;
use App\Models\MaterialLot;
use App\Models\MaterialStock;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Setting;
use App\Models\StudyMaterialConsumption;
use App\Models\Supplier;
use App\Models\Warehouse;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class InventoryController extends Controller
{
    /**
     * Display the inventory dashboard.
     */
    public function index(Request $request): Response
    {
        // Scoping por unidad (fuente única): el catálogo de materiales es global, pero las
        // existencias, movimientos, almacenes, lotes y OC se filtran por la unidad del usuario.
        $branchId = $request->user()->scopedBranch($request->input('branch_id'));

        $materials = Material::with([
            'stocks' => fn ($q) => $branchId ? $q->where('branch_id', $branchId)->with('branch') : $q->with('branch'),
            'supplier:id,name',
        ])->orderBy('name')->get();
        $branches = Branch::all();

        $recentEntries = MaterialEntry::with(['material', 'branch', 'warehouse:id,name'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->latest()
            ->limit(80)
            ->get();

        $warehouses = \App\Models\Warehouse::active()->with('branch:id,name')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('branch_id')->get();

        // ── Inventario avanzado (flag propio): proveedores, lotes/caducidades, OC, costeo ──
        $inventarioAvanzado = (bool) Setting::get('inventario_avanzado_enabled', false);
        $suppliers = $purchaseOrders = $lots = $expiringLots = $costing = collect();

        if ($inventarioAvanzado) {
            $suppliers = Supplier::orderBy('name')->get();

            $lots = MaterialLot::with(['material:id,name,measure_unit', 'branch:id,name', 'warehouse:id,name'])
                ->where('quantity', '>', 0)
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->orderBy('expiry_date')->get();

            // Alertas: lotes con caducidad dentro de 90 días (o ya vencidos) con existencia.
            $expiringLots = $lots->filter(fn ($l) => $l->expiry_date
                && $l->expiry_date->lte(Carbon::now()->addDays(90)))->values();

            $purchaseOrders = PurchaseOrder::with(['supplier:id,name', 'branch:id,name', 'items.material:id,name,measure_unit', 'creator:id,name'])
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->latest()->limit(100)->get();

            // Costeo por procedimiento: consumo real × costo unitario, agrupado por estudio.
            $costing = StudyMaterialConsumption::with([
                'study:id,patient_id,branch_id,study_date',
                'study.patient:id,first_name,paternal_last_name',
                'study.branch:id,name',
                'material:id,name,cost',
            ])->latest()->limit(400)->get()
                ->groupBy('study_id')
                ->map(function ($rows) {
                    $study = $rows->first()->study;
                    return [
                        'study_id' => $study?->id,
                        'patient' => $study?->patient
                            ? trim("{$study->patient->first_name} {$study->patient->paternal_last_name}")
                            : '—',
                        'branch' => $study?->branch?->name ?? '—',
                        'date' => $study?->study_date,
                        'items' => $rows->count(),
                        'total_cost' => round($rows->sum(fn ($r) => (float) $r->quantity * (float) ($r->material->cost ?? 0)), 2),
                    ];
                })->values();
        }
        // ── CEYE, camas y carro rojo: módulo hospitalario (depende de quirofano_enabled). Apagado
        // en el demo RIS-PACS: ni se consultan ni se muestran sus pestañas. Código conservado. ──
        $hospitalModules = \App\Support\SurgicalModules::hospitalEnabled();
        $ceyeLoads = $beds = $crashCarts = collect();
        if ($hospitalModules) {
            $ceyeLoads = \App\Models\SterilizationLoad::with(['warehouse.branch:id,name', 'studies:studies.id'])
                ->orderByDesc('load_date')->limit(50)->get();

            $beds = \App\Models\Bed::active()->with(['branch:id,name', 'currentAssignment.patient:id,first_name,paternal_last_name'])
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->orderBy('branch_id')->orderBy('name')->get();
            $crashCarts = \App\Models\CrashCart::active()->with(['branch:id,name', 'checks' => fn ($q) => $q->latest('check_date')->limit(1)->with('checker:id,name')])
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->get();
        }

        return Inertia::render('Inventory', [
            'hospitalModules' => $hospitalModules,
            'warehouses' => $warehouses,
            'ceyeLoads' => $ceyeLoads,
            'beds' => $beds,
            'crashCarts' => $crashCarts,
            'bedAreas' => \App\Models\Bed::AREAS,
            'bedStatuses' => \App\Models\Bed::STATUSES,
            'crashCartItems' => \App\Models\CrashCart::ITEMS,
            'materials' => $materials,
            'branches' => $branches,
            'recentEntries' => $recentEntries,
            // Inventario avanzado (flag propio).
            'inventarioAvanzado' => $inventarioAvanzado,
            'suppliers' => $suppliers,
            'lots' => $lots,
            'expiringLots' => $expiringLots,
            'purchaseOrders' => $purchaseOrders,
            'poStatuses' => PurchaseOrder::STATUSES,
            'costing' => $costing,
            'successMessage' => session('success'),
        ]);
    }

    /** Recalcula la existencia por lote/caducidad/almacén tras un movimiento. */
    private function applyLot(int $materialId, int $branchId, ?int $warehouseId, ?string $lot, ?string $expiry, float $delta): void
    {
        if (! $lot && ! $expiry) {
            return; // sin lote: solo afecta el total per-sucursal (material_stock)
        }
        $row = MaterialLot::firstOrCreate(
            [
                'material_id' => $materialId,
                'branch_id' => $branchId,
                'warehouse_id' => $warehouseId,
                'lot_number' => $lot,
            ],
            ['expiry_date' => $expiry, 'quantity' => 0],
        );
        if ($expiry && ! $row->expiry_date) {
            $row->expiry_date = $expiry;
        }
        $row->quantity = max(0, (float) $row->quantity + $delta);
        $row->save();
    }

    /**
     * Store a new material (catalogue entry).
     */
    public function storeMaterial(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'provider' => 'required|string|max:255',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'measure_unit' => 'required|string|max:50',
            'presentation' => 'required|string|max:100',
            'cost' => 'required|numeric|min:0',
            'min_quantity' => 'required|numeric|min:0',
            'active' => 'boolean',
        ]);

        DB::beginTransaction();

        try {
            $material = Material::create($validated);

            // Initialize stock as 0 for all branches
            $branches = Branch::all();
            foreach ($branches as $branch) {
                MaterialStock::firstOrCreate([
                    'material_id' => $material->id,
                    'branch_id' => $branch->id,
                ], [
                    'quantity' => 0.00,
                ]);
            }

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'INVENTORY_MATERIAL_CREATE',
                'description' => "Material creado: {$material->name} (Proveedor: {$material->provider})",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            DB::commit();

            return redirect()->back()->with('success', 'Material creado exitosamente.');

        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->withErrors(['error' => 'Error al crear material: ' . $e->getMessage()]);
        }
    }

    /**
     * Log a purchase / entry of material stock.
     */
    public function addStock(Request $request)
    {
        $validated = $request->validate([
            'material_id' => 'required|exists:materials,id',
            'branch_id' => 'required|exists:branches,id',
            'warehouse_id' => 'nullable|exists:warehouses,id',
            'quantity' => 'required|numeric',
            'lot_number' => 'nullable|string|max:100',
            'expiry_date' => 'nullable|date',
            'invoice_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string',
            'entry_date' => 'required|date',
        ]);

        DB::beginTransaction();

        try {
            // Log the material entry
            $entry = MaterialEntry::create([
                'material_id' => $validated['material_id'],
                'branch_id' => $validated['branch_id'],
                'warehouse_id' => $validated['warehouse_id'] ?? null,
                'quantity' => $validated['quantity'],
                'lot_number' => $validated['lot_number'] ?? null,
                'expiry_date' => $validated['expiry_date'] ?? null,
                'invoice_number' => $validated['invoice_number'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'entry_date' => Carbon::parse($validated['entry_date']),
            ]);

            // Increment branch stock (supports positive or negative additions)
            $stock = MaterialStock::firstOrCreate([
                'material_id' => $validated['material_id'],
                'branch_id' => $validated['branch_id'],
            ], [
                'quantity' => 0.00,
            ]);

            $stock->quantity += (float) $validated['quantity'];
            $stock->save();

            // Existencia por lote/caducidad/almacén (si se especificó lote o caducidad).
            $this->applyLot(
                (int) $validated['material_id'], (int) $validated['branch_id'],
                $validated['warehouse_id'] ?? null, $validated['lot_number'] ?? null,
                $validated['expiry_date'] ?? null, (float) $validated['quantity'],
            );

            $material = Material::find($validated['material_id']);
            $branch = Branch::find($validated['branch_id']);

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'INVENTORY_STOCK_ADD',
                'description' => "Entrada de stock: {$validated['quantity']} {$material->measure_unit} de {$material->name} a sucursal {$branch->name}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            DB::commit();

            return redirect()->back()->with('success', 'Stock ingresado correctamente.');

        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->withErrors(['error' => 'Error al registrar entrada de stock: ' . $e->getMessage()]);
        }
    }

    /**
     * Transfer stock between branches.
     */
    public function transfer(Request $request)
    {
        $validated = $request->validate([
            'material_id' => 'required|exists:materials,id',
            'from_branch_id' => 'required|exists:branches,id',
            'to_branch_id' => 'required|exists:branches,id|different:from_branch_id',
            'quantity' => 'required|numeric|min:0.01',
            'notes' => 'nullable|string',
        ]);

        DB::beginTransaction();

        try {
            $material = Material::findOrFail($validated['material_id']);
            $fromBranch = Branch::findOrFail($validated['from_branch_id']);
            $toBranch = Branch::findOrFail($validated['to_branch_id']);
            $qty = (float) $validated['quantity'];

            // Decrement source stock
            $fromStock = MaterialStock::firstOrCreate([
                'material_id' => $material->id,
                'branch_id' => $fromBranch->id,
            ], [
                'quantity' => 0.00,
            ]);
            $fromStock->quantity -= $qty;
            $fromStock->save();

            // Increment destination stock
            $toStock = MaterialStock::firstOrCreate([
                'material_id' => $material->id,
                'branch_id' => $toBranch->id,
            ], [
                'quantity' => 0.00,
            ]);
            $toStock->quantity += $qty;
            $toStock->save();

            // Log entries (one outbound negative, one inbound positive)
            MaterialEntry::create([
                'material_id' => $material->id,
                'branch_id' => $fromBranch->id,
                'quantity' => -$qty,
                'invoice_number' => 'TRANSFER',
                'notes' => "Transferencia saliente hacia {$toBranch->name}. " . ($validated['notes'] ?? ''),
                'entry_date' => Carbon::now(),
            ]);

            MaterialEntry::create([
                'material_id' => $material->id,
                'branch_id' => $toBranch->id,
                'quantity' => $qty,
                'invoice_number' => 'TRANSFER',
                'notes' => "Transferencia entrante desde {$fromBranch->name}. " . ($validated['notes'] ?? ''),
                'entry_date' => Carbon::now(),
            ]);

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'INVENTORY_TRANSFER',
                'description' => "Traspaso de inventario: {$qty} {$material->measure_unit} de {$material->name} transferidos de {$fromBranch->name} a {$toBranch->name}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            DB::commit();

            return redirect()->back()->with('success', 'Traspaso de inventario completado con éxito.');

        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->withErrors(['error' => 'Error en el traspaso de inventario: ' . $e->getMessage()]);
        }
    }

    // ─────────────────────────── Inventario avanzado ───────────────────────────

    /** Alta/edición de proveedor. */
    public function storeSupplier(Request $request)
    {
        $validated = $request->validate([
            'id' => 'nullable|exists:suppliers,id',
            'name' => 'required|string|max:255',
            'contact_name' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
            'rfc' => 'nullable|string|max:13',
            'address' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
            'active' => 'boolean',
        ]);

        $supplier = Supplier::updateOrCreate(
            ['id' => $validated['id'] ?? null],
            collect($validated)->except('id')->all(),
        );

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'INVENTORY_SUPPLIER_SAVE',
            'description' => "Proveedor guardado: {$supplier->name}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Proveedor guardado.');
    }

    /** Alta de almacén dentro de una sucursal. */
    public function storeWarehouse(Request $request)
    {
        $validated = $request->validate([
            'branch_id' => 'required|exists:branches,id',
            'name' => 'required|string|max:255',
            'type' => 'required|in:general,ceye,quirofano',
            'active' => 'boolean',
        ]);

        Warehouse::firstOrCreate(
            ['branch_id' => $validated['branch_id'], 'name' => $validated['name']],
            ['type' => $validated['type'], 'active' => $validated['active'] ?? true],
        );

        return redirect()->back()->with('success', 'Almacén creado.');
    }

    /** Crea una orden de compra (estado borrador) con sus renglones. */
    public function storePurchaseOrder(Request $request)
    {
        $validated = $request->validate([
            'supplier_id' => 'nullable|exists:suppliers,id',
            'branch_id' => 'required|exists:branches,id',
            'order_date' => 'nullable|date',
            'expected_date' => 'nullable|date',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.material_id' => 'required|exists:materials,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.unit_cost' => 'nullable|numeric|min:0',
        ]);

        $po = DB::transaction(function () use ($validated, $request) {
            $folio = 'OC-' . str_pad((string) (PurchaseOrder::max('id') + 1), 5, '0', STR_PAD_LEFT);
            $total = collect($validated['items'])->sum(fn ($i) => (float) $i['quantity'] * (float) ($i['unit_cost'] ?? 0));

            $po = PurchaseOrder::create([
                'folio' => $folio,
                'supplier_id' => $validated['supplier_id'] ?? null,
                'branch_id' => $validated['branch_id'],
                'status' => 'borrador',
                'order_date' => $validated['order_date'] ?? Carbon::now()->toDateString(),
                'expected_date' => $validated['expected_date'] ?? null,
                'total' => $total,
                'notes' => $validated['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            foreach ($validated['items'] as $it) {
                $po->items()->create([
                    'material_id' => $it['material_id'],
                    'quantity' => $it['quantity'],
                    'unit_cost' => $it['unit_cost'] ?? 0,
                ]);
            }

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'PURCHASE_ORDER_CREATE',
                'description' => "Orden de compra {$po->folio} creada (" . count($validated['items']) . ' renglones)',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $po;
        });

        return redirect()->back()->with('success', "Orden de compra {$po->folio} creada.");
    }

    /** Cambia el estado de la OC. Al pasar a "recibida", genera entradas de stock. */
    public function updatePurchaseOrderStatus(Request $request, int $id)
    {
        $validated = $request->validate([
            'status' => 'required|in:' . implode(',', PurchaseOrder::STATUSES),
        ]);

        $po = PurchaseOrder::with('items')->findOrFail($id);

        if ($po->status === 'recibida') {
            return redirect()->back()->withErrors(['error' => 'La orden ya fue recibida.']);
        }

        DB::transaction(function () use ($po, $validated, $request) {
            if ($validated['status'] === 'recibida') {
                foreach ($po->items as $item) {
                    $qty = (float) $item->quantity;

                    MaterialStock::firstOrCreate(
                        ['material_id' => $item->material_id, 'branch_id' => $po->branch_id],
                        ['quantity' => 0],
                    )->increment('quantity', $qty);

                    MaterialEntry::create([
                        'material_id' => $item->material_id,
                        'branch_id' => $po->branch_id,
                        'quantity' => $qty,
                        'lot_number' => $item->lot_number,
                        'expiry_date' => $item->expiry_date,
                        'invoice_number' => $po->folio,
                        'notes' => "Recepción de orden de compra {$po->folio}",
                        'entry_date' => Carbon::now(),
                    ]);

                    $this->applyLot((int) $item->material_id, (int) $po->branch_id, null,
                        $item->lot_number, $item->expiry_date?->toDateString(), $qty);

                    $item->update(['received_quantity' => $qty]);
                }
                $po->received_at = Carbon::now();
                $po->received_by = Auth::id();
            }

            $po->status = $validated['status'];
            $po->save();

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'PURCHASE_ORDER_STATUS',
                'description' => "Orden de compra {$po->folio} → {$po->status}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return redirect()->back()->with('success', "Orden de compra {$po->folio}: {$po->status}.");
    }
}

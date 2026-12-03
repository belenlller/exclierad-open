<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\IncomeEntry;
use App\Models\ExpenseEntry;
use App\Models\Branch;
use App\Enums\UserRole;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class FinanceController extends Controller
{
    /**
     * Display listings of all financial items.
     */
    public function index(Request $request): Response
    {
        $user = Auth::user();
        
        // Filters
        $startDate = $request->input('start_date', Carbon::now()->startOfMonth()->toDateString());
        $endDate = $request->input('end_date', Carbon::now()->endOfMonth()->toDateString());
        // Scoping por unidad (fuente única): casado a su unidad si no ve todas.
        $branchId = $user->scopedBranch($request->input('branch_id'));

        // Bank Accounts
        $bankAccounts = BankAccount::orderBy('alias')->get();

        // Income query
        // El paciente del ingreso va por el pago → sus estudios → paciente
        // (payments NO tiene patient_id; el vínculo es vía el pivote payment_study).
        $incomeQuery = IncomeEntry::with(['branch', 'user', 'payment.studies.patient'])
            ->whereDate('entry_date', '>=', $startDate)
            ->whereDate('entry_date', '<=', $endDate);

        // Expense query
        $expenseQuery = ExpenseEntry::with(['branch', 'user'])
            ->whereDate('entry_date', '>=', $startDate)
            ->whereDate('entry_date', '<=', $endDate);

        if ($branchId) {
            $incomeQuery->where('branch_id', $branchId);
            $expenseQuery->where('branch_id', $branchId);
        }

        $incomeEntries = $incomeQuery->orderBy('entry_date', 'desc')->get()
            ->each(fn ($e) => $e->setAttribute('type_label', self::typeLabel('income', $e->type)));
        $expenseEntries = $expenseQuery->orderBy('entry_date', 'desc')->get()
            ->each(fn ($e) => $e->setAttribute('type_label', self::typeLabel('expense', $e->type)));

        // Summaries
        $totalIncome = (float) $incomeEntries->sum('amount');
        $totalExpense = (float) $expenseEntries->sum('amount');
        $netBalance = $totalIncome - $totalExpense;

        $branches = Branch::visibleTo($user)->get();

        return Inertia::render('Finances', [
            'bankAccounts' => $bankAccounts,
            'incomeEntries' => $incomeEntries,
            'expenseEntries' => $expenseEntries,
            'branches' => $branches,
            'kpis' => [
                'total_income' => $totalIncome,
                'total_expense' => $totalExpense,
                'net_balance' => $netBalance,
            ],
            'filters' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
                'branch_id' => $branchId ? (int)$branchId : null,
            ]
        ]);
    }

    /**
     * Store or update a bank account.
     */
    public function storeBankAccount(Request $request)
    {
        $request->validate([
            'id' => 'nullable|exists:bank_accounts,id',
            'alias' => 'required|string|max:255',
            'bank_name' => 'required|string|max:255',
            'account_number' => 'required|string|max:50',
            'clabe' => 'nullable|string|max:50',
            'estimated_balance' => 'required|numeric',
            'active' => 'required|boolean',
        ]);

        $user = Auth::user();
        if ($user->role !== UserRole::ADMIN) {
            abort(403, 'No autorizado.');
        }

        BankAccount::updateOrCreate(
            ['id' => $request->id],
            [
                'alias' => $request->alias,
                'bank_name' => $request->bank_name,
                'account_number' => $request->account_number,
                'clabe' => $request->clabe,
                'estimated_balance' => (float) $request->estimated_balance,
                'active' => $request->active,
            ]
        );

        return redirect()->back()->with('success', 'Cuenta bancaria guardada exitosamente.');
    }

    /**
     * Códigos enteros de income_entries.type / expense_entries.type.
     *
     * Las columnas son INT (códigos reservados: ingreso 3 = cobro POS de estudio;
     * egreso 1 = gasto general, 2 = honorarios, 4 = cheque). Finances.vue manda categorías como string; aquí se mapean a su
     * código entero. Los códigos 5+ son propios del sistema y no chocan con los
     * reservados 1-4.
     */
    private const INCOME_TYPE_CODES = [
        'manual_adjustment' => 1, // Ajuste manual / caja
        'capital' => 5,           // Inyección de capital
        'reimbursement' => 6,     // Reembolso
    ];

    private const EXPENSE_TYPE_CODES = [
        'materials' => 1,    // Compra de insumos (gasto general)
        'fees' => 2,         // Honorarios médicos
        'petty_cash' => 5,   // Caja chica
        'services' => 6,     // Servicios (luz, agua, internet)
        'rent' => 7,         // Renta
        'maintenance' => 8,  // Mantenimiento de equipos
    ];

    /** Nombre de cada código para la columna «Categoría» (antes se mostraba el número). */
    private const INCOME_TYPE_LABELS = [
        1 => 'Ajuste manual / caja',
        3 => 'Cobro de estudios',
        5 => 'Inyección de capital',
        6 => 'Reembolso',
    ];

    private const EXPENSE_TYPE_LABELS = [
        1 => 'Compra de insumos',
        2 => 'Honorarios médicos',
        4 => 'Cheque',
        5 => 'Caja chica',
        6 => 'Servicios',
        7 => 'Renta',
        8 => 'Mantenimiento de equipos',
    ];

    public static function typeLabel(string $mode, mixed $code): string
    {
        $labels = $mode === 'income' ? self::INCOME_TYPE_LABELS : self::EXPENSE_TYPE_LABELS;

        return $labels[(int) $code] ?? 'Otro';
    }

    /**
     * Create manual income or expense entries.
     */
    public function storeEntry(Request $request)
    {
        $request->validate([
            'mode' => 'required|in:income,expense',
            'amount' => 'required|numeric|min:0.01',
            'concept' => 'required|string|max:500',
            'branch_id' => 'required|exists:branches,id',
            'entry_date' => 'required|date',
        ]);

        // La columna `type` es INT: validar contra el catálogo del modo
        // correspondiente y traducir la categoría string de la UI a su código.
        $typeCodes = $request->mode === 'income'
            ? self::INCOME_TYPE_CODES
            : self::EXPENSE_TYPE_CODES;

        $request->validate([
            'type' => 'required|string|in:' . implode(',', array_keys($typeCodes)),
        ]);

        $typeCode = $typeCodes[$request->type];

        $user = Auth::user();

        if ($request->mode === 'income') {
            IncomeEntry::create([
                'branch_id' => $request->branch_id,
                'user_id' => $user->id,
                'amount' => (float) $request->amount,
                'concept' => $request->concept,
                'type' => $typeCode,
                'entry_date' => Carbon::parse($request->entry_date),
            ]);
        } else {
            ExpenseEntry::create([
                'branch_id' => $request->branch_id,
                'user_id' => $user->id,
                'amount' => (float) $request->amount,
                'concept' => $request->concept,
                'type' => $typeCode,
                'entry_date' => Carbon::parse($request->entry_date),
            ]);
        }

        return redirect()->back()->with('success', 'Registro financiero añadido exitosamente.');
    }
}

<?php

namespace App\Http\Controllers;

use App\Domain\Billing\Exceptions\DiscountApprovalException;
use App\Domain\Billing\PaymentMethodCatalog;
use App\Domain\Billing\Services\PaymentCancellationService;
use App\Domain\Billing\Services\PaymentChangeService;
use App\Domain\Billing\Services\PaymentFiscalService;
use App\Domain\Billing\Services\ReceiptFolioService;
use App\Domain\Billing\TenderBreakdown;
use App\Domain\Billing\TenderCoverRules;
use App\Domain\Loyalty\Services\LoyaltyService;
use App\Domain\Reports\CashCutService;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\IncomeEntry;
use App\Models\Payment;
use App\Models\PaymentCategory;
use App\Models\PaymentTender;
use App\Models\PaymentTenderCover;
use App\Models\Study;
use App\Models\User;
use App\Support\CajaLetterhead;
use App\Support\Terms;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;

class PaymentController extends Controller
{
    /** Descuento máximo (en % del subtotal) que la caja aplica sin aprobación de un Administrador. */
    public const MAX_DISCOUNT_WITHOUT_APPROVAL = 10.0;

    /** Intentos de PIN de aprobación fallidos permitidos por cajero antes de frenar (15 min). */
    private const PIN_MAX_ATTEMPTS = 5;

    private const PIN_DECAY_SECONDS = 900;

    /**
     * Nota de venta / recibo imprimible de un pago.
     *
     * Toda cifra proviene de los montos ya persistidos server-side (payments,
     * payment_categories, payment_tenders). NO se recalcula nada: la verdad del cobro vive en BD.
     *
     * Pagos sin folio (anteriores a esta numeración): se les asigna el folio consecutivo
     * bajo demanda la primera vez que se pide su recibo (ReceiptFolioService).
     */
    public function receipt($id, ReceiptFolioService $folios, PaymentMethodCatalog $catalog, PaymentFiscalService $fiscal, LoyaltyService $loyalty)
    {
        $payment = Payment::with([
            'branch',
            'collectedBy',
            'discountApprovedBy:id,name',
            'categories.studyType',
            'studies.patient',
            'studies.payer:id,name',
            'studies.doctor', // médico tratante (lo imprime el recibo)
            'studies.costs.studyType:id,name',
            'tenders.covers', // formas de pago (split) y qué ampara cada una
        ])->findOrFail($id);

        // M-001: finanzas ve todo recibo; caja solo los de su sucursal (PaymentPolicy::view).
        $this->authorize('view', $payment);

        // Folio de nota de venta: asignación transaccional, idempotente.
        $folios->ensureFolio($payment);

        // Desglose de servicios: cada payment_category es una línea (P.Unit s/IVA).
        // Cant = 1 por categoría (se cobra por estudio/categoría individual).
        $lines = $payment->categories->map(function ($cat) {
            return [
                'concept' => $cat->studyType?->name ?? 'Servicio',
                'unit_price' => (float) $cat->amount, // s/IVA, ya con descuento prorrateado
                'quantity' => 1,
                'amount' => (float) $cat->amount,
            ];
        });

        // Desglose por forma de pago con "qué ampara" cada una (renglones netos del cambio).
        $labels = $catalog->labels();
        $serviceLabels = [];
        foreach ($payment->studies as $study) {
            foreach ($study->costs as $cost) {
                $serviceLabels[$study->id.':'.$cost->study_type_id] = $cost->studyType->name ?? 'Servicio';
            }
        }
        $tenderLines = TenderBreakdown::lines($payment);
        $tenders = array_map(function ($line) use ($payment, $labels, $serviceLabels, $tenderLines) {
            $tender = $line['tender_id'] ? $payment->tenders->firstWhere('id', $line['tender_id']) : null;
            $covers = $tender ? $tender->covers->map(fn ($c) => $serviceLabels[$c->study_id.':'.$c->study_type_id] ?? 'Servicio')->all() : [];

            return [
                'label' => $labels[$line['method']] ?? $line['method'],
                'amount' => $line['amount'],
                'card_last4' => $tender?->card_last4,
                'card_bank' => $tender?->card_bank,
                'reference' => $tender?->reference,
                'covers' => $covers ?: (count($tenderLines) === 1 ? ['Todos los servicios'] : ['Sin especificar']),
            ];
        }, $tenderLines);

        // Paciente y médico tratante: los del primer estudio asociado al pago.
        $firstStudy = $payment->studies->first();
        $patient = $firstStudy?->patient;
        $referringDoctor = $firstStudy?->doctor;

        $intent = $fiscal->effectiveIntent($payment, $tenderLines);

        // Quién paga: el convenio si todo el cobro es crédito convenio; si no, el paciente.
        $convenio = $firstStudy?->payer?->name;
        $byConvenio = $tenderLines !== [] && collect($tenderLines)->every(fn ($l) => $l['method'] === PaymentMethod::CREDITO->value);
        $payerName = $byConvenio && $convenio ? $convenio : null;
        $payerPhone = $byConvenio ? null : (trim(($patient?->phone_primary ?? '').' '.($patient?->phone_secondary ?? '')) ?: null);

        return view('payment-receipt', [
            'payment' => $payment,
            // Membrete de la sede del cobro con la identidad fiscal del emisor activo en Facturapi y, lo
            // que falte, la marca (Impresos v2: PrintBrand::forCaja).
            'emisor' => $emisor = CajaLetterhead::emisor(),
            'doc' => \App\Support\Impresos\PrintBrand::forCaja($payment->branch, $emisor),
            'lines' => $lines,
            'tenders' => $tenders,
            'intentLabel' => PaymentFiscalService::intentLabel($intent),
            'patient' => $patient,
            'payerName' => $payerName,
            'payerPhone' => $payerPhone,
            'convenio' => $convenio,
            'referringDoctor' => $referringDoctor,
            // Montos derivados estrictamente de lo guardado:
            // subtotal s/IVA es la suma de categorías ANTES de descuento.
            'grossSubtotal' => (float) $payment->subtotal,
            'discount' => (float) $payment->discount_amount,
            'tax' => (float) $payment->tax,
            'total' => (float) $payment->total,
            // Cliente frecuente: pagado con puntos / ganados / saldo, de los movimientos de ESTE
            // cobro (una reimpresión dice lo mismo que el papel original).
            'loyalty' => $loyalty->summaryForPayment((int) $payment->id),
        ]);
    }

    /**
     * Store a new payment (Checkout/Cobro POS).
     *
     * Reglas de caja (todas en el servidor):
     *  - IVA 16 % y total recalculados aquí; el cliente nunca manda montos finales.
     *  - Tarjeta: últimos 4 dígitos y banco OPCIONALES (hay tarjetas sin datos impresos).
     *  - Pago mixto: cada forma indica qué ampara (servicios del cobro); entre todas, todo.
     *  - Solo el efectivo da cambio: las demás formas no pueden pasar del total.
     *  - Descuento > 10 %: lo aprueba un Administrador identificado por su PIN (el PIN identifica,
     *    el chequeo de rol autoriza). Intentos fallidos con freno y en audit_log.
     *  - Con el corte del día del cajero ya cerrado no se cobra.
     *  - Intención de factura (PG / CD / ninguna) y simulacro se guardan como dato.
     *  - Cliente frecuente: el canje es la forma de pago Puntos (no cobrado). Saldo, tope y
     *    elegibilidad se validan ANTES de crear nada; canje antes que acumulación.
     */
    public function store(Request $request, CashCutService $cuts, PaymentMethodCatalog $catalog, LoyaltyService $loyalty)
    {
        // M-001: además del gate 'can:cobrar' de la ruta, la Policy fija el punto único de verdad.
        $this->authorize('create', Payment::class);

        $validated = $request->validate([
            'study_ids' => 'required|array|min:1',
            'study_ids.*' => 'exists:studies,id',
            // Forma de pago única (compatibilidad). Si llega `tenders`, se ignora.
            'payment_method' => ['nullable', Rule::in(PaymentMethod::values())],
            'card_last4' => 'nullable|digits:4',
            'card_bank' => 'nullable|string|max:100',
            'reference' => 'nullable|string|max:100',
            // Formas de pago MÚLTIPLES (split): una por forma.
            'tenders' => 'nullable|array|min:1',
            'tenders.*.method' => ['required_with:tenders', Rule::in(PaymentMethod::values())],
            'tenders.*.amount' => 'required_with:tenders|numeric|min:0.01',
            'tenders.*.card_last4' => 'nullable|digits:4',
            'tenders.*.card_bank' => 'nullable|string|max:100',
            'tenders.*.reference' => 'nullable|string|max:100',
            // Qué ampara cada forma: claves "estudio:servicio" de los servicios del cobro.
            'tenders.*.covers' => 'nullable|array',
            'tenders.*.covers.*' => ['string', 'regex:/^\d+:\d+$/'],
            'discount_type' => 'required|in:pesos,percentage',
            'discount_amount' => 'required|numeric|min:0',
            // Motivo de descuento (catálogo discount_reasons). Se exige si hay descuento (abajo).
            'discount_reason_id' => 'nullable|exists:discount_reasons,id',
            // PIN del Administrador que aprueba un descuento mayor al 10 %.
            'discount_approver_pin' => 'nullable|string|max:10',
            // Importe recibido (efectivo): opcional; el cambio se calcula server-side.
            'amount_tendered' => 'nullable|numeric|min:0',
            'invoice_intent' => ['nullable', Rule::in(PaymentFiscalService::INTENTS)],
            'is_drill' => 'nullable|boolean',
            'billing_folio' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
        ]);

        $user = Auth::user();
        $studyIds = array_values(array_unique(array_map('intval', $validated['study_ids'])));
        // Una unidad sin caja no cobra (tampoco quien ve todas): sus estudios se cobran cuando se encienda.
        $this->ensureBranchModule(\App\Models\Study::whereKey($studyIds)->pluck('branch_id'), \App\Enums\BranchModule::CAJA, 'error');
        $pinKey = 'discount-pin:'.$user->id;

        if (RateLimiter::tooManyAttempts($pinKey, self::PIN_MAX_ATTEMPTS)) {
            $minutes = (int) ceil(RateLimiter::availableIn($pinKey) / 60);

            return redirect()->back()->withErrors([
                'error' => "Error al procesar el pago: demasiados PIN de aprobación incorrectos. Espera {$minutes} min o pide al Administrador que cobre.",
            ]);
        }

        DB::beginTransaction();

        try {
            // 0. Con el corte de hoy cerrado, este cajero ya no cobra.
            if ($cuts->isClosed($user->id, Carbon::today()->toDateString())) {
                throw new \Exception('Tu corte de hoy ya está cerrado: no puedes registrar más cobros hoy. Pide a otro cajero que cobre.');
            }

            // 1. Verify studies are not already paid
            $studies = Study::whereIn('id', $studyIds)->with(['costs.studyType:id,name', 'studyTypes:id,name', 'patient'])->get();
            foreach ($studies as $study) {
                if ($study->isPaid()) {
                    throw new \Exception("El estudio ID #{$study->id} ya cuenta con un pago registrado.");
                }
                // PV-02: un estudio cancelado no se cobra.
                if ($study->status === \App\Enums\StudyStatus::CANCELADO) {
                    throw new \Exception("El estudio ID #{$study->id} está cancelado: no se cobra.");
                }
            }

            // 2. Strict Server-Side Pricing Recalculation
            $subtotal = 0.0;
            $costsByStudyAndType = [];

            foreach ($studies as $study) {
                foreach ($study->costs as $cost) {
                    $subtotal += (float) $cost->price;
                    $costsByStudyAndType[] = [
                        'study_type_id' => $cost->study_type_id,
                        'price' => (float) $cost->price,
                    ];
                }
            }

            if ($subtotal <= 0) {
                throw new \Exception("El subtotal calculado para los estudios seleccionados es de $0.00. No se puede cobrar.");
            }

            // Calculate discount amount in pesos (un-disclaiming percentages)
            $discountInput = (float) $validated['discount_amount'];
            $discountAmountReal = $validated['discount_type'] === 'percentage'
                ? $subtotal * ($discountInput / 100.0)
                : $discountInput;

            // Clamp discount to avoid negative totals
            if ($discountAmountReal > $subtotal) {
                $discountAmountReal = $subtotal;
            }

            // Si hay descuento, el motivo (catálogo discount_reasons) es obligatorio.
            $discountReasonId = $validated['discount_reason_id'] ?? null;
            if ($discountAmountReal > 0 && ! $discountReasonId) {
                throw new \Exception('Selecciona el motivo del descuento.');
            }
            if ($discountAmountReal <= 0) {
                $discountReasonId = null; // sin descuento, sin motivo
            }

            // Descuento mayor al 10 %: aprobación de un Administrador (rol verificado aquí).
            $discountPercent = $discountAmountReal / $subtotal * 100.0;
            $approver = $discountPercent > self::MAX_DISCOUNT_WITHOUT_APPROVAL + 0.0001
                ? $this->discountApprover($user, $validated['discount_approver_pin'] ?? null)
                : null;

            // Net amount without IVA
            $netSubtotal = $subtotal - $discountAmountReal;

            // Recalculate 16% IVA tax and total strictly server side
            $tax = $netSubtotal * 0.16;
            $total = $netSubtotal * 1.16;
            $totalRounded = round($total, 2);

            // Formas de pago: siempre se guardan como renglones (lo RECIBIDO, bruto); el cambio
            // vive en change_given y sale del efectivo (ver TenderBreakdown).
            $tenders = $this->normalizeTenders($validated, $totalRounded);
            $validKeys = TenderCoverRules::keysForStudies($studies);

            foreach ($tenders as $i => $t) {
                $method = PaymentMethod::from($t['method']);
                // Puntos no se elige en el selector: entra por el canje de la tarjeta (validado abajo).
                if (! $catalog->isActive($method->value)) {
                    throw new \Exception('La forma de pago "'.$catalog->label($method->value).'" está oculta en el catálogo.');
                }
                $tenders[$i]['covers'] = TenderCoverRules::normalize($t['covers'] ?? []);
            }
            if ($error = TenderCoverRules::check(array_column($tenders, 'covers'), $validKeys)) {
                throw new \Exception($error);
            }

            // Comparaciones en centavos enteros (BM-02): el importe exacto del total redondeado se acepta.
            $totalCents = self::cents($totalRounded);
            $sumTenders = round(array_sum(array_column($tenders, 'amount')), 2);
            if (array_sum(array_map(fn ($t) => self::cents($t['amount']), $tenders)) < $totalCents) {
                throw new \Exception('Las formas de pago suman $'.number_format($sumTenders, 2).', menor al total de $'.number_format($totalRounded, 2).'.');
            }
            $nonCashTenders = array_filter($tenders, fn ($t) => $t['method'] !== PaymentMethod::EFECTIVO->value);
            $nonCash = round(array_sum(array_column($nonCashTenders, 'amount')), 2);
            if (array_sum(array_map(fn ($t) => self::cents($t['amount']), $nonCashTenders)) > $totalCents) {
                throw new \Exception('Las formas distintas de efectivo suman $'.number_format($nonCash, 2).', más que el total de $'
                    .number_format($totalRounded, 2).': solo el efectivo da cambio.');
            }
            $changeGiven = round($sumTenders - $totalRounded, 2);
            $hasCash = in_array(PaymentMethod::EFECTIVO->value, array_column($tenders, 'method'), true);
            // "Recibí" del recibo = el efectivo entregado por el cliente (bruto); el cambio sale de ahí.
            $cashReceived = round(array_sum(array_map(fn ($t) => $t['method'] === PaymentMethod::EFECTIVO->value ? $t['amount'] : 0, $tenders)), 2);

            // 2b. TARJETA DE CLIENTE FRECUENTE — canje. La UI topa, pero la AUTORIDAD es este
            // bloque: se valida ANTES de crear nada y, si algo no cuadra, la excepción revienta
            // la transacción entera (sin cobro parcial ni saldo negativo).
            $isDrill = (bool) ($validated['is_drill'] ?? false);
            $loyaltyPatient = $loyalty->eligiblePatient($studies);
            $pointsRedeemed = round(array_sum(array_map(
                fn ($t) => $t['method'] === PaymentMethod::PUNTOS->value ? $t['amount'] : 0,
                $tenders,
            )) / LoyaltyService::POINT_VALUE, 2);
            if ($pointsRedeemed > 0) {
                if ($isDrill) {
                    throw new \Exception('En un cobro de simulacro no se canjean puntos.');
                }
                if (! LoyaltyService::enabled()) {
                    throw new \Exception('Esta instalación no usa la tarjeta de cliente frecuente: no se canjean puntos. El cobro NO se registró.');
                }
                if (! $loyaltyPatient) {
                    throw new \Exception('La tarjeta de cliente frecuente solo aplica a estudios de Público en General de un mismo paciente. El cobro NO se registró.');
                }
                if (self::cents($pointsRedeemed * LoyaltyService::POINT_VALUE) > $totalCents) {
                    throw new \Exception('El canje de puntos no puede exceder el total del cobro ($'.number_format($total, 2).'). El cobro NO se registró.');
                }
                $card = $loyalty->cardFor($loyaltyPatient, lock: true);
                if (! $card) {
                    throw new \Exception('El paciente no tiene tarjeta de cliente frecuente: no hay puntos que canjear. El cobro NO se registró.');
                }
                $loyalty->assertCanRedeem($card, $pointsRedeemed);
            }

            $dominant = collect($tenders)->sortByDesc(fn ($t) => (float) $t['amount'])->first();

            // 3. Resolve Branch
            // Prioritize receptor branch, or fallback to first study's branch
            $branchId = $user->branch_id ?? $studies->first()->branch_id;

            // 4. Create Main Payment Record (with tax / c/IVA)
            // El folio de nota de venta se asigna aquí mismo, dentro de la
            // transacción del cobro: si el cobro se revierte, el folio también.
            $payment = Payment::create([
                'branch_id' => $branchId,
                'collected_by' => $user->id,
                'payment_method' => $dominant['method'],
                'card_last4' => $dominant['card_last4'] ?? null,
                'card_bank' => $dominant['card_bank'] ?? null,
                'reference' => $dominant['reference'] ?? null,
                'subtotal' => $subtotal,
                'tax' => $tax,
                'discount_amount' => $discountAmountReal,
                'discount_type' => $validated['discount_type'],
                'discount_reason_id' => $discountReasonId,
                'discount_approved_by' => $approver?->id,
                'total' => $total,
                'amount_tendered' => $hasCash ? $cashReceived : null,
                'change_given' => $hasCash ? $changeGiven : null,
                'receipt_folio' => app(ReceiptFolioService::class)->next(),
                'billing_folio' => $validated['billing_folio'] ?? null,
                'invoice_intent' => $validated['invoice_intent'] ?? null,
                'is_drill' => $isDrill,
                'notes' => $validated['notes'] ?? null,
            ]);

            // 5. Link Studies to Payment (payment_study pivot)
            $payment->studies()->attach($studyIds);

            // 5b. Formas de pago (payment_tenders) y qué ampara cada una.
            foreach ($tenders as $t) {
                $tender = PaymentTender::create([
                    'payment_id' => $payment->id,
                    'method' => $t['method'],
                    'amount' => (float) $t['amount'],
                    'card_last4' => $t['card_last4'] ?? null,
                    'card_bank' => $t['card_bank'] ?? null,
                    'reference' => $t['reference'] ?? null,
                ]);
                foreach ($t['covers'] as $key) {
                    [$coverStudyId, $coverTypeId] = array_map('intval', explode(':', $key));
                    PaymentTenderCover::create([
                        'payment_tender_id' => $tender->id,
                        'study_id' => $coverStudyId,
                        'study_type_id' => $coverTypeId,
                    ]);
                }
            }

            // 6. Record Category payments s/IVA applying proportional discount
            // Formula: category_amount = base_price * (1 - total_discount / total_subtotal)
            // This guarantees Sum(payment_categories.amount) = subtotal - discount_amount_real
            // And Sum(payment_categories.amount) * 1.16 = total. Absolute perfection.
            $discountFactor = $subtotal > 0 ? (($subtotal - $discountAmountReal) / $subtotal) : 1.0;

            $categoryLines = [];
            foreach ($costsByStudyAndType as $item) {
                PaymentCategory::create([
                    'payment_id' => $payment->id,
                    'study_type_id' => $item['study_type_id'],
                    'amount' => $item['price'] * $discountFactor,
                ]);
                $categoryLines[] = ['study_type_id' => $item['study_type_id'], 'amount' => $item['price'] * $discountFactor];
            }

            // Lo que NO es dinero del cliente: cortesía (regalo) y puntos (canje). No es ingreso ni
            // acumula puntos; el convenio sí es ingreso (por cobrar).
            $notPaid = round(array_sum(array_map(
                fn ($t) => in_array($t['method'], [PaymentMethod::CORTESIA->value, PaymentMethod::PUNTOS->value], true) ? $t['amount'] : 0,
                $tenders,
            )), 2);
            $paidAmount = round(max(0.0, $totalRounded - $notPaid), 2);

            // 6b. TARJETA DE CLIENTE FRECUENTE — canje y acumulación, en ese ORDEN: los puntos que
            // gana este ticket no financian su propio canje. Se acumula sobre lo REALMENTE cobrado
            // con IVA: sin lo pagado con puntos ni con cortesía (un cobro 100 % con puntos acumula 0).
            // Un simulacro no mueve puntos.
            $pointsEarned = 0.0;
            if ($loyaltyPatient && ! $isDrill) {
                $paidFactor = $totalRounded > 0 ? $paidAmount / $totalRounded : 0.0;
                $pointsEarned = $loyalty->pointsForLines(array_map(
                    fn ($l) => ['study_type_id' => $l['study_type_id'], 'amount' => $l['amount'] * $paidFactor],
                    $categoryLines,
                ));

                if ($pointsRedeemed > 0 || $pointsEarned > 0) {
                    $card = $loyalty->ensureCard($loyaltyPatient, 'caja');
                    $servicesLabel = $studies->flatMap(fn ($s) => $s->studyTypes->pluck('name'))->unique()->implode(', ') ?: 'Cobro de estudios';
                    if ($pointsRedeemed > 0) {
                        $loyalty->redeem($card, $pointsRedeemed, 'Canje en cobro: '.$servicesLabel, $payment->id, (string) $payment->receipt_folio);
                    }
                    if ($pointsEarned > 0) {
                        $loyalty->accrue($card, $pointsEarned, $servicesLabel, $payment->id, (string) $payment->receipt_folio);
                    }
                }
            }

            // 7. Register Cash Drawer Entry (IncomeEntry): solo lo que es ingreso. Cortesía y puntos
            // no lo son; el convenio sí (por cobrar). Un simulacro tampoco.
            if (! $payment->is_drill && $paidAmount > 0) {
                IncomeEntry::create([
                    'payment_id' => $payment->id,
                    'branch_id' => $branchId,
                    'user_id' => $user->id,
                    'amount' => $paidAmount,
                    'concept' => 'Cobro POS - Estudios #'.implode(', #', $studyIds),
                    'type' => 3, // Study Payment category
                    'entry_date' => Carbon::now(),
                ]);
            }

            // NOTA (ciclo RIS, regla de producto): el PAGO NO mueve el estado clínico.
            // "Para entrega" solo lo pone la aprobación de la interpretación — el
            // estado de cobro vive en la columna Pago (derivada de payments).

            // 8. Log activity to Audit Trail
            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'POS_CHECKOUT',
                'study_id' => $studies->first()->id, // Anchor to primary study
                'description' => ($payment->is_drill ? '[SIMULACRO] ' : '')."Cobro POS exitoso. Pago ID #{$payment->id} de $".number_format($total, 2)
                    .' para estudios: #'.implode(', #', $studyIds).' con '.implode(' + ', array_unique(array_column($tenders, 'method'))),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'new_values' => [
                    'payment_id' => $payment->id,
                    'subtotal' => $subtotal,
                    'discount' => $discountAmountReal,
                    'tax' => $tax,
                    'total' => $total,
                    'invoice_intent' => $payment->invoice_intent,
                    'is_drill' => $payment->is_drill,
                    'points_redeemed' => $pointsRedeemed,
                    'points_earned' => $pointsEarned,
                ],
            ]);

            if ($approver) {
                AuditLog::create([
                    'user_id' => $user->id,
                    'action' => 'DISCOUNT_APPROVED',
                    'study_id' => $studies->first()->id,
                    'model_type' => Payment::class,
                    'model_id' => $payment->id,
                    'description' => sprintf(
                        'Descuento de %s %% ($%s) en el cobro #%d aprobado por el Administrador %s (#%d).',
                        number_format($discountPercent, 2),
                        number_format($discountAmountReal, 2),
                        $payment->id,
                        $approver->name,
                        $approver->id,
                    ),
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                    'new_values' => ['approved_by' => $approver->id, 'percent' => round($discountPercent, 2)],
                ]);
            }

            DB::commit();

            $message = "Pago registrado. Nota de venta folio #{$payment->receipt_folio}.";
            if ($pointsRedeemed > 0) {
                $message .= ' Canje de '.number_format($pointsRedeemed, 2).' pts aplicado.';
            }
            if ($pointsEarned > 0) {
                $message .= ' El paciente ganó '.number_format($pointsEarned, 2).' pts (saldo '
                    .number_format($loyalty->balanceFor($loyaltyPatient), 2).').';
            }

            return redirect()->back()->with('success', $message);

        } catch (\Exception $e) {
            DB::rollBack();

            // PIN que no corresponde a un Administrador: cuenta para el freno y queda en bitácora
            // (fuera de la transacción revertida).
            if ($e instanceof DiscountApprovalException && $e->pinRejected) {
                RateLimiter::hit($pinKey, self::PIN_DECAY_SECONDS);
                AuditLog::create([
                    'user_id' => $user->id,
                    'action' => 'DISCOUNT_PIN_REJECTED',
                    'description' => 'PIN de aprobación de descuento rechazado (no corresponde a un Administrador activo).',
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            }

            return redirect()->back()->withErrors([
                'error' => 'Error al procesar el pago: '.$e->getMessage(),
            ]);
        }
    }

    /**
     * Corrige un cobro ya registrado (folio, intención, formas, qué ampara, notas, simulacro),
     * con bitácora. Los montos no se tocan. Reglas de quién puede en PaymentChangeService.
     */
    public function update(Request $request, Payment $payment, PaymentChangeService $changes)
    {
        $validated = $request->validate([
            'billing_folio' => 'sometimes|nullable|string|max:255',
            'invoice_intent' => ['sometimes', 'nullable', Rule::in(PaymentFiscalService::INTENTS)],
            'notes' => 'sometimes|nullable|string|max:2000',
            'is_drill' => 'sometimes|boolean',
            'tenders' => 'sometimes|array',
            'tenders.*.id' => 'required|integer',
            'tenders.*.method' => ['sometimes', Rule::in(PaymentMethod::values())],
            'tenders.*.card_last4' => 'sometimes|nullable|digits:4',
            'tenders.*.card_bank' => 'sometimes|nullable|string|max:100',
            'tenders.*.reference' => 'sometimes|nullable|string|max:100',
            'tenders.*.covers' => 'sometimes|array',
            'tenders.*.covers.*' => ['string', 'regex:/^\d+:\d+$/'],
            'reason' => 'nullable|string|max:255',
        ]);

        $count = $changes->apply($payment, $validated, $request->user(), $request->ip());

        return redirect()->back()->with('success', $count > 0
            ? "Cobro #{$payment->id} corregido ({$count} cambio(s) en la bitácora)."
            : 'Sin cambios que guardar.');
    }

    /**
     * Cancela un cobro con motivo y autorización de supervisión. No se borra nada: el cobro queda
     * marcado, sale del corte y sus estudios vuelven a pendientes. Reglas en PaymentCancellationService.
     */
    public function cancel(Request $request, Payment $payment, PaymentCancellationService $cancellations)
    {
        $this->authorize('cancel', $payment);

        $validated = $request->validate([
            'reason' => 'required|string|min:5|max:255',
            'supervisor_pin' => 'nullable|string|max:10',
        ], [
            'reason.required' => 'Escribe el motivo de la cancelación.',
            'reason.min' => 'Escribe el motivo de la cancelación.',
        ]);

        $cancellations->cancel(
            $payment,
            $request->user(),
            $validated['reason'],
            $validated['supervisor_pin'] ?? null,
            $request->ip(),
            $request->userAgent(),
        );

        return redirect()->back()->with('success', "Cobro #{$payment->id} (nota {$payment->receipt_folio}) cancelado. ".ucfirst(Terms::text('corte.sus_estudios', 'sus estudios')).' quedaron pendientes de pago.');
    }

    /**
     * Renglones de pago a partir de la entrada: `tenders` (uno o varios) o la forma única
     * de compatibilidad. En efectivo único, el renglón guarda lo recibido.
     *
     * @return list<array<string, mixed>>
     */
    /** Pesos → centavos enteros, redondeando al centavo (BM-02: las comparaciones de caja no usan floats). */
    private static function cents(float|int|string $pesos): int
    {
        return (int) round(round((float) $pesos, 6) * 100);
    }

    private function normalizeTenders(array $validated, float $total): array
    {
        if (! empty($validated['tenders'])) {
            return array_map(fn ($t) => [
                'method' => $t['method'],
                'amount' => round((float) $t['amount'], 2),
                'card_last4' => $t['card_last4'] ?? null,
                'card_bank' => $t['card_bank'] ?? null,
                'reference' => $t['reference'] ?? null,
                'covers' => $t['covers'] ?? [],
            ], array_values($validated['tenders']));
        }

        $method = $validated['payment_method'] ?? null;
        if (! $method) {
            throw new \Exception('Selecciona una forma de pago.');
        }

        $amount = $total;
        $tendered = $validated['amount_tendered'] ?? null;
        if ($method === PaymentMethod::EFECTIVO->value && $tendered !== null && $tendered !== '') {
            if (self::cents((float) $tendered) < self::cents($total)) {
                throw new \Exception('El importe recibido ($'.number_format((float) $tendered, 2).') es menor al total de $'.number_format($total, 2).'.');
            }
            $amount = round((float) $tendered, 2);
        }

        return [[
            'method' => $method,
            'amount' => $amount,
            'card_last4' => $validated['card_last4'] ?? null,
            'card_bank' => $validated['card_bank'] ?? null,
            'reference' => $validated['reference'] ?? null,
            'covers' => [],
        ]];
    }

    /**
     * Administrador que aprueba un descuento mayor al 10 %.
     *
     * El PIN solo IDENTIFICA al aprobador; lo que autoriza es que ese usuario tenga rol Admin y
     * esté activo, verificado aquí. Si quien cobra ya es Admin, se aprueba a sí mismo.
     */
    private function discountApprover(User $cashier, ?string $pin): User
    {
        if ($cashier->role === UserRole::ADMIN) {
            return $cashier;
        }

        $pin = trim((string) $pin);
        if ($pin === '') {
            throw new DiscountApprovalException('Un descuento mayor al 10 % requiere el PIN de un Administrador.');
        }

        $approver = User::where('pin', $pin)->where('active', true)->first();
        if (! $approver || $approver->role !== UserRole::ADMIN) {
            throw new DiscountApprovalException('El PIN no corresponde a un Administrador activo: el descuento mayor al 10 % no se aprobó.', true);
        }

        return $approver;
    }
}

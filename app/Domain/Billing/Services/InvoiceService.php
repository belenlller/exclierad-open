<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Exceptions\BillingException;
use App\Enums\PaymentMethod;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Emisor;
use App\Models\IncomeEntry;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentCategory;
use App\Models\Study;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Orquesta la facturación CFDI. Reglas:
 *  - Todo PUE; solo se factura lo ya pagado (verdad del cobro = `payments`, nunca flags).
 *  - Totales/IVA 16% recalculados server-side; jamás del cliente.
 *  - Factura timbrada = inmutable; cancelar = flujo CFDI.
 */
class InvoiceService
{
    public function __construct(private FacturapiClient $facturapi) {}

    private function disk(): string
    {
        return (string) config('filesystems.uploads_disk', 'local');
    }

    /** Asegura que el cliente exista en Facturapi; cachea su id en el modelo. */
    public function resolveCustomer(Client $client, Emisor $emisor): string
    {
        if ($client->facturapi_customer_id) {
            return $client->facturapi_customer_id;
        }

        $created = $this->facturapi->createCustomer([
            'legal_name' => $client->legal_name,
            'tax_id' => $client->tax_id,
            'tax_system' => $client->tax_system,
            'email' => $client->email,
            'address' => ['zip' => $client->zip],
        ], $this->secretKey($emisor));

        $client->forceFill(['facturapi_customer_id' => $created['id']])->save();

        return $created['id'];
    }

    /**
     * Construye los conceptos del CFDI a partir de categorías de pago (study_type + amount s/IVA).
     * Devuelve [items, subtotal, tax, total] con IVA 16% server-side.
     *
     * @param  Collection<int,PaymentCategory>  $categories
     * @return array{items:array,subtotal:float,tax:float,total:float}
     */
    private function buildItemsFromCategories(Collection $categories, Emisor $emisor): array
    {
        $items = [];
        $subtotal = 0.0;

        foreach ($categories as $cat) {
            $studyType = $cat->studyType;
            $unitPrice = (float) $cat->amount; // s/IVA, ya con descuento prorrateado
            $subtotal += $unitPrice;

            $items[] = [
                'quantity' => 1,
                'product' => [
                    'description' => $studyType?->name ?? 'Servicio',
                    'product_key' => $studyType?->sat_product_key ?: $emisor->default_sat_product_key,
                    'unit_key' => $emisor->default_sat_unit_key,
                    'price' => round($unitPrice, 2),
                    'tax_included' => false,
                    'taxes' => [['type' => 'IVA', 'rate' => 0.16]],
                ],
                'study_type_id' => $cat->study_type_id,
            ];
        }

        $tax = round($subtotal * 0.16, 2);
        $total = round($subtotal * 1.16, 2);

        return ['items' => $items, 'subtotal' => round($subtotal, 2), 'tax' => $tax, 'total' => $total];
    }

    /**
     * FLUJO A — Factura normal. El cobro ya existe (PUE). Solo mes en curso.
     */
    public function createNormalInvoice(Payment $payment, Client $client, User $user): Invoice
    {
        $emisor = $this->defaultEmisor();

        if ($payment->isCancelled()) {
            throw new BillingException('Ese cobro está cancelado: no se factura.', 422);
        }

        // Regla: solo se factura el mes en curso (la fecha del CFDI = hoy, no se retrocede).
        if (! Carbon::parse($payment->created_at)->isSameMonth(Carbon::now())) {
            throw new BillingException('Solo se puede facturar un cobro del mes en curso.', 422);
        }

        $payment->loadMissing('categories.studyType', 'studies');
        if ($payment->categories->isEmpty()) {
            throw new BillingException('El cobro no tiene conceptos para facturar.', 422);
        }

        $built = $this->buildItemsFromCategories($payment->categories, $emisor);
        $studyIds = $payment->studies->pluck('id')->all();

        $invoice = new Invoice([
            'type' => Invoice::TYPE_NORMAL,
            'emisor_id' => $emisor->id,
            'client_id' => $client->id,
            'branch_id' => $payment->branch_id,
            'status' => Invoice::STATUS_DRAFT,
            'subtotal' => $built['subtotal'],
            'tax' => $built['tax'],
            'total' => $built['total'],
            // Forma SAT por la regla de caja: la del renglón de mayor monto sin contar puntos.
            'payment_form' => app(PaymentFiscalService::class)->satFormaPago($payment),
            'payment_method' => 'PUE',
            'cfdi_use' => $client->default_cfdi_use ?: $emisor->default_cfdi_use,
            'created_by' => $user->id,
        ]);

        return $this->stampAndPersist($invoice, $client, $emisor, $built['items'], $studyIds, [$payment->id], $user);
    }

    /**
     * FLUJO C — Factura GLOBAL de Público en General (CFDI 4.0 + Información Global). Consolida
     * cobros YA pagados de público general que no pidieron factura. Un renglón por concepto, con
     * el paciente en la descripción (trazabilidad). Candado: no re-factura cobros ya timbrados.
     *
     * @param  int[]  $paymentIds
     */
    public function createGlobal(array $paymentIds, Carbon $date, User $user): Invoice
    {
        $emisor = $this->defaultEmisor();
        $client = $this->publicoGeneralClient($emisor);

        $payments = Payment::with(['categories.studyType', 'studies.patient'])
            ->whereIn('id', $paymentIds)
            ->active()
            ->whereDoesntHave('invoices', fn ($q) => $q->where('status', Invoice::STATUS_STAMPED))
            ->get();
        if ($payments->isEmpty()) {
            throw new BillingException('No hay cobros válidos sin factura en la selección.', 422);
        }

        $items = [];
        $studyIds = [];
        $subtotal = 0.0;
        foreach ($payments as $payment) {
            $patient = optional($payment->studies->first())->patient;
            $pacName = $patient?->full_name ?? '';
            $studyId = optional($payment->studies->first())->id;
            foreach ($payment->categories as $cat) {
                $price = (float) $cat->amount;
                if ($price <= 0) {
                    continue;
                }
                $subtotal += $price;
                $sn = $cat->studyType?->name ?? 'Servicio';
                $items[] = [
                    'quantity' => 1,
                    'product' => [
                        'description' => ($pacName !== '' ? $pacName.' - ' : '').$sn,
                        'product_key' => $cat->studyType?->sat_product_key ?: $emisor->default_sat_product_key,
                        'unit_key' => $emisor->default_sat_unit_key,
                        'price' => round($price, 2),
                        'tax_included' => false,
                        'taxes' => [['type' => 'IVA', 'rate' => 0.16]],
                    ],
                    'study_type_id' => $cat->study_type_id,
                ];
                $studyIds[] = $studyId;
            }
        }
        if (! count($items)) {
            throw new BillingException('Los cobros seleccionados no tienen conceptos facturables.', 422);
        }

        $subtotal = round($subtotal, 2);
        $invoice = new Invoice([
            'type' => Invoice::TYPE_GLOBAL,
            'emisor_id' => $emisor->id,
            'client_id' => $client->id,
            'branch_id' => $user->branch_id,
            'status' => Invoice::STATUS_DRAFT,
            'subtotal' => $subtotal,
            'tax' => round($subtotal * 0.16, 2),
            'total' => round($subtotal * 1.16, 2),
            'payment_form' => '01',   // efectivo (convención de la factura global)
            'payment_method' => 'PUE',
            'cfdi_use' => 'S01',      // Sin efectos fiscales (público en general)
            'period_start' => $date->copy()->startOfDay(),
            'period_end' => $date->copy()->startOfDay(),
            'created_by' => $user->id,
        ]);

        // Nodo Información Global: Periodicidad Diaria + mes + año del corte.
        $global = ['periodicity' => 'day', 'months' => $date->format('m'), 'year' => (int) $date->format('Y')];

        return $this->stampAndPersist($invoice, $client, $emisor, $items, $studyIds, $payments->pluck('id')->all(), $user, ['global' => $global]);
    }

    /** Cliente receptor "Público en General" (RFC genérico XAXX010101000). Siempre debe existir. */
    public function publicoGeneralClient(?Emisor $emisor = null): Client
    {
        $emisor = $emisor ?: $this->defaultEmisor();

        return Client::firstOrCreate(
            ['tax_id' => 'XAXX010101000', 'legal_name' => 'PUBLICO EN GENERAL'],
            ['tax_system' => '616', 'zip' => $emisor->codigo_postal ?? '', 'default_cfdi_use' => 'S01'],
        );
    }

    /**
     * FLUJO B — Factura concentradora (dependencia). Los estudios NO estaban pagados; al facturar se
     * generan sus pagos (verdad del cobro) y se timbra una sola factura PUE. Cualquier periodo.
     *
     * @param  int[]  $studyIds
     */
    public function createConcentradora(
        int $payerId,
        array $studyIds,
        Client $client,
        string $paymentMethod,
        User $user,
        ?string $notes = null,
    ): Invoice {
        $emisor = $this->defaultEmisor();

        // FASE 1 — COBRO. La dependencia ya pagó: registramos el pago y la factura en
        // borrador con sus conceptos. Esta transacción commitea SIEMPRE, independiente del
        // timbrado: la verdad del cobro (payments) no puede perderse porque Facturapi falle.
        $ctx = DB::transaction(function () use ($payerId, $studyIds, $client, $paymentMethod, $user, $notes, $emisor) {
            // 1. Validar estudios: de la dependencia, no pagados.
            $studies = Study::whereIn('id', $studyIds)->where('payer_id', $payerId)->with('costs')->get();
            if ($studies->count() !== count($studyIds)) {
                throw new BillingException('Algún estudio no pertenece a la dependencia seleccionada.', 422);
            }
            foreach ($studies as $study) {
                if ($study->isPaid()) {
                    throw new BillingException("El estudio #{$study->id} ya tiene pago registrado.", 422);
                }
            }

            // 2. Recalcular server-side desde study_costs (s/IVA). Sin descuento (precio convenido).
            $subtotal = 0.0;
            $costLines = [];
            foreach ($studies as $study) {
                foreach ($study->costs as $cost) {
                    $subtotal += (float) $cost->price;
                    $costLines[] = ['study_type_id' => $cost->study_type_id, 'price' => (float) $cost->price];
                }
            }
            if ($subtotal <= 0) {
                throw new BillingException('El subtotal de los estudios seleccionados es $0.00.', 422);
            }
            $tax = round($subtotal * 0.16, 2);
            $total = round($subtotal * 1.16, 2);
            $branchId = $user->branch_id ?? $studies->first()->branch_id;

            // 3. Generar el PAGO (la dependencia ya pagó) — VERDAD DEL COBRO, no flag.
            $payment = Payment::create([
                'branch_id' => $branchId,
                'collected_by' => $user->id,
                'payment_method' => $paymentMethod,
                'subtotal' => round($subtotal, 2),
                'tax' => $tax,
                'discount_amount' => 0,
                'discount_type' => 'pesos',
                'total' => $total,
                'receipt_folio' => app(ReceiptFolioService::class)->next(),
                'notes' => $notes ?? 'Factura concentradora dependencia #'.$payerId,
            ]);
            $payment->studies()->attach($studyIds);

            foreach ($costLines as $line) {
                PaymentCategory::create([
                    'payment_id' => $payment->id,
                    'study_type_id' => $line['study_type_id'],
                    'amount' => round($line['price'], 2),
                ]);
            }

            IncomeEntry::create([
                'payment_id' => $payment->id,
                'branch_id' => $branchId,
                'user_id' => $user->id,
                'amount' => $total,
                'concept' => 'Factura concentradora dependencia #'.$payerId.' - estudios #'.implode(', #', $studyIds),
                'type' => 3,
                'entry_date' => Carbon::now(),
            ]);

            // 4. Construir conceptos desde las categorías recién creadas y guardar la factura
            //    en borrador con sus snapshots (estudios/conceptos/pago ligados).
            $payment->load('categories.studyType');
            $built = $this->buildItemsFromCategories($payment->categories, $emisor);

            $period = $studies->pluck('study_date')->filter()->sort();

            $invoice = new Invoice([
                'type' => Invoice::TYPE_CONCENTRADORA,
                'emisor_id' => $emisor->id,
                'client_id' => $client->id,
                'payer_id' => $payerId,
                'branch_id' => $branchId,
                'status' => Invoice::STATUS_DRAFT,
                'subtotal' => $built['subtotal'],
                'tax' => $built['tax'],
                'total' => $built['total'],
                'payment_form' => PaymentMethod::tryFrom($paymentMethod)?->satFormaPago() ?? '99',
                'payment_method' => 'PUE',
                'cfdi_use' => $client->default_cfdi_use ?: $emisor->default_cfdi_use,
                'period_start' => $period->first() ? Carbon::parse($period->first()) : null,
                'period_end' => $period->last() ? Carbon::parse($period->last()) : null,
                'created_by' => $user->id,
            ]);
            $invoice->save();
            $this->syncRelations($invoice, $built['items'], $studyIds, [$payment->id]);

            return ['invoice_id' => $invoice->id, 'items' => $built['items'], 'study_ids' => $studyIds];
        });

        // FASE 2 — TIMBRADO (best-effort). Si Facturapi no está configurado o falla, la
        // factura queda en estado 'error' con el detalle, PERO el cobro ya quedó firme: los
        // estudios aparecen pagados. Luego se puede retimbrar cuando exista la llave.
        $invoice = Invoice::findOrFail($ctx['invoice_id']);
        $this->tryStampConcentradora($invoice, $client, $emisor, $ctx['items'], $ctx['study_ids'], $user);

        return $invoice->refresh();
    }

    /**
     * Timbra una concentradora ya persistida (cobro firme). NO lanza si falla: deja la
     * factura en 'error' con el detalle para reintentar. Las relaciones ya se ligaron en la fase 1.
     */
    private function tryStampConcentradora(Invoice $invoice, Client $client, Emisor $emisor, array $items, array $studyIds, User $user): void
    {
        try {
            $customerId = $this->resolveCustomer($client, $emisor);

            $cfdiItems = array_map(function ($it) {
                unset($it['study_type_id']);

                return $it;
            }, $items);

            $payload = [
                'customer' => $customerId,
                'use' => $invoice->cfdi_use,
                'payment_form' => $invoice->payment_form,
                'payment_method' => 'PUE',
                'items' => $cfdiItems,
            ];
            if ($invoice->series) {
                $payload['series'] = $invoice->series;
            }

            $stamped = $this->facturapi->createInvoice($payload, $this->secretKey($emisor));
        } catch (BillingException $e) {
            // El cobro ya está firme (fase 1). Solo marcamos el timbrado pendiente/fallido.
            $invoice->update([
                'status' => Invoice::STATUS_ERROR,
                'last_error' => 'Cobro registrado. Timbrado CFDI pendiente: '.$e->getMessage(),
            ]);

            return;
        }

        $invoice->fill([
            'status' => Invoice::STATUS_STAMPED,
            'facturapi_invoice_id' => $stamped['id'] ?? null,
            'uuid' => $stamped['uuid'] ?? null,
            'folio' => $stamped['folio_number'] ?? null,
            'total' => $stamped['total'] ?? $invoice->total,
            'stamped_at' => Carbon::now(),
            'last_error' => null,
        ])->save();

        $this->storeArtifacts($invoice, $emisor);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'CFDI_STAMP',
            'study_id' => $studyIds[0] ?? null,
            'description' => "CFDI {$invoice->type} timbrado #{$invoice->id} (UUID {$invoice->uuid}) por $".number_format((float) $invoice->total, 2),
        ]);
    }

    /**
     * Timbra en Facturapi y persiste invoice + conceptos (snapshots) + pagos + XML/PDF.
     *
     * @param  array  $items  conceptos con clave extra 'study_type_id' (se quita antes de enviar)
     * @param  int[]  $studyIds
     * @param  int[]  $paymentIds
     */
    private function stampAndPersist(
        Invoice $invoice,
        Client $client,
        Emisor $emisor,
        array $items,
        array $studyIds,
        array $paymentIds,
        User $user,
        array $extra = [],
    ): Invoice {
        $customerId = $this->resolveCustomer($client, $emisor);

        // Quitar el study_type_id antes de enviar a Facturapi (no es parte del payload CFDI).
        $cfdiItems = array_map(function ($it) {
            unset($it['study_type_id']);

            return $it;
        }, $items);

        $payload = [
            'customer' => $customerId,
            'use' => $invoice->cfdi_use,
            'payment_form' => $invoice->payment_form,
            'payment_method' => 'PUE',
            'items' => $cfdiItems,
        ];
        if ($invoice->series) {
            $payload['series'] = $invoice->series;
        }
        // $extra: payload adicional (p.ej. el nodo 'global' = Información Global de la factura global).
        $payload = array_merge($payload, $extra);

        try {
            $stamped = $this->facturapi->createInvoice($payload, $this->secretKey($emisor));
        } catch (BillingException $e) {
            // Normal: registra el intento fallido (status error) para reintentar.
            // Concentradora: corre dentro de DB::transaction → este save se revierte junto con el pago.
            $invoice->status = Invoice::STATUS_ERROR;
            $invoice->last_error = $e->getMessage();
            $invoice->save();
            throw $e;
        }

        $invoice->fill([
            'status' => Invoice::STATUS_STAMPED,
            'facturapi_invoice_id' => $stamped['id'] ?? null,
            'uuid' => $stamped['uuid'] ?? null,
            'folio' => $stamped['folio_number'] ?? null,
            'total' => $stamped['total'] ?? $invoice->total,
            'stamped_at' => Carbon::now(),
            'last_error' => null,
        ])->save();

        $this->syncRelations($invoice, $items, $studyIds, $paymentIds);
        $this->storeArtifacts($invoice, $emisor);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'CFDI_STAMP',
            'study_id' => $studyIds[0] ?? null,
            'description' => "CFDI {$invoice->type} timbrado #{$invoice->id} (UUID {$invoice->uuid}) por $".number_format((float) $invoice->total, 2),
        ]);

        return $invoice;
    }

    /** Liga conceptos (snapshots fiscales), estudios y pagos a la factura. */
    private function syncRelations(Invoice $invoice, array $items, array $studyIds, array $paymentIds): void
    {
        // Un estudio puede tener varias categorías → se adjunta una fila de concepto por item.
        foreach ($items as $i => $it) {
            $studyId = $studyIds[$i] ?? $studyIds[0];
            $invoice->studies()->attach($studyId, [
                'study_type_id' => $it['study_type_id'],
                'description' => $it['product']['description'],
                'sat_product_key' => $it['product']['product_key'],
                'sat_unit_key' => $it['product']['unit_key'],
                'quantity' => $it['quantity'],
                'unit_price' => $it['product']['price'],
                'amount' => round($it['product']['price'] * $it['quantity'], 2),
                'tax' => round($it['product']['price'] * $it['quantity'] * 0.16, 2),
            ]);
        }
        $invoice->payments()->syncWithoutDetaching($paymentIds);
    }

    /** Descarga y guarda XML + PDF del CFDI en el disco de uploads. */
    private function storeArtifacts(Invoice $invoice, Emisor $emisor): void
    {
        if (! $invoice->facturapi_invoice_id) {
            return;
        }
        try {
            $key = $this->secretKey($emisor);
            $xml = $this->facturapi->downloadInvoiceXml($invoice->facturapi_invoice_id, $key);
            $pdf = $this->facturapi->downloadInvoicePdf($invoice->facturapi_invoice_id, $key);
            $base = "cfdi/{$invoice->id}/{$invoice->uuid}";
            Storage::disk($this->disk())->put("{$base}.xml", $xml);
            Storage::disk($this->disk())->put("{$base}.pdf", $pdf);
            $invoice->forceFill(['xml_path' => "{$base}.xml", 'pdf_path' => "{$base}.pdf"])->save();
        } catch (\Throwable $e) {
            // El CFDI ya está timbrado; si falla la descarga, se puede reintentar luego. El mensaje de Facturapi
            // (BillingException) puede traer RFC o nombre: de ese solo van clase, código y longitud; el estado y el
            // tipo de error ya los registró FacturapiClient.
            \Illuminate\Support\Facades\Log::warning('CFDI: no se pudieron guardar XML/PDF', ['invoice' => $invoice->id]
                + ($e instanceof \App\Domain\Billing\Exceptions\BillingException ? \App\Support\ThirdPartyLog::exception($e) : ['e' => $e->getMessage()]));
        }
    }

    /** Cancela el CFDI ante el SAT y marca la factura. */
    public function cancel(Invoice $invoice, string $motive, User $user, ?string $substitution = null): Invoice
    {
        if (! $invoice->isStamped()) {
            throw new BillingException('Solo se puede cancelar una factura timbrada.', 422);
        }
        $emisor = $invoice->emisor;
        $this->facturapi->cancelInvoice($invoice->facturapi_invoice_id, $motive, $substitution, $this->secretKey($emisor));

        $invoice->forceFill([
            'status' => Invoice::STATUS_CANCELED,
            'canceled_at' => Carbon::now(),
            'cancellation_reason' => $motive,
        ])->save();

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'CFDI_CANCEL',
            'description' => "CFDI cancelado #{$invoice->id} (UUID {$invoice->uuid}) motivo {$motive}",
        ]);

        return $invoice;
    }

    /** Emisor por defecto (el primero activo). Multi-emisor: resolver por sucursal/contexto a futuro. */
    public function defaultEmisor(): Emisor
    {
        $emisor = Emisor::where('active', true)->orderBy('id')->first();
        if (! $emisor) {
            throw new BillingException('No hay un emisor de facturación configurado.', 500);
        }

        return $emisor;
    }

    /** Llave secreta del emisor. v1: la de config (test). Multi-emisor: resolver de Secret Manager por ref. */
    private function secretKey(Emisor $emisor): ?string
    {
        return null; // usa config('services.facturapi.api_key') por defecto en FacturapiClient
    }
}

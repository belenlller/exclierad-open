<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\PaymentMethodCatalog;
use App\Domain\Billing\TenderCoverRules;
use App\Domain\Reports\CashCutService;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\PaymentChangeLog;
use App\Models\PaymentTenderCover;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * CORRECCIONES A UN COBRO YA REGISTRADO, siempre con bitácora (payment_change_logs, append-only).
 *
 * Qué se corrige: folio de factura, intención de factura, notas, simulacro y, por forma de pago,
 * la forma (sin tocar el monto), los datos de tarjeta/referencia y "qué ampara". Los MONTOS no se
 * tocan nunca: los recalcula el servidor al cobrar.
 *
 * Quién:
 *  - Corte ABIERTO: el cajero que cobró o un supervisor de caja (gate `supervisar-caja`).
 *  - Corte CERRADO: solo un Administrador, y con motivo. El corte cerrado no se edita: el cambio
 *    queda en la bitácora marcado "después del cierre" y el corte lo muestra en Revisar.
 *  - Simulacro: solo un Administrador (marcarlo saca el cobro del corte).
 *  - Canje de puntos: no se cambia desde aquí (mueve el saldo de la tarjeta).
 */
final class PaymentChangeService
{
    public function __construct(
        private readonly CashCutService $cuts,
        private readonly PaymentMethodCatalog $catalog,
    ) {}

    /**
     * @param  array<string, mixed>  $data  entrada ya validada por el controlador
     * @return int número de campos cambiados
     */
    public function apply(Payment $payment, array $data, User $by, ?string $ip = null): int
    {
        if ($payment->isCancelled()) {
            throw ValidationException::withMessages(['error' => 'Ese cobro está cancelado: ya no se corrige.']);
        }

        $payment->loadMissing(['tenders.covers', 'studies.costs.studyType:id,name', 'collectedBy:id,name']);
        $cut = $this->cuts->cutForPayment($payment);
        $isAdmin = $by->role === UserRole::ADMIN;

        if ($cut && ! $isAdmin) {
            throw new AuthorizationException(sprintf(
                'El corte del %s de %s ya está cerrado: solo un Administrador puede modificar este cobro.',
                $cut->cut_date->format('d/m/Y'),
                $payment->collectedBy->name ?? 'el cajero',
            ));
        }
        if (! $cut && ! $isAdmin && $by->id !== (int) $payment->collected_by && ! Gate::forUser($by)->allows('supervisar-caja')) {
            throw new AuthorizationException('Solo el cajero que cobró o un supervisor de caja puede modificar este cobro.');
        }

        $reason = trim((string) ($data['reason'] ?? '')) ?: null;
        if ($cut && ! $reason) {
            throw ValidationException::withMessages(['reason' => 'El corte ya está cerrado: escribe el motivo del cambio.']);
        }

        $changes = [];

        DB::transaction(function () use ($payment, $data, $isAdmin, &$changes) {
            foreach (['billing_folio', 'invoice_intent', 'notes'] as $field) {
                if (! array_key_exists($field, $data)) {
                    continue;
                }
                $new = $data[$field] === null ? null : (trim((string) $data[$field]) ?: null);
                if ($new !== $payment->{$field}) {
                    $changes[] = [$field, $payment->{$field}, $new];
                    $payment->{$field} = $new;
                }
            }

            if (array_key_exists('is_drill', $data) && (bool) $data['is_drill'] !== (bool) $payment->is_drill) {
                if (! $isAdmin) {
                    throw new AuthorizationException('Solo un Administrador marca o desmarca un cobro como simulacro.');
                }
                $changes[] = ['is_drill', $payment->is_drill ? 'sí' : 'no', $data['is_drill'] ? 'sí' : 'no'];
                $payment->is_drill = (bool) $data['is_drill'];
            }

            if (! empty($data['tenders'])) {
                $this->applyTenders($payment, $data['tenders'], $changes);
            }

            if ($payment->isDirty()) {
                $payment->save();
            }
        });

        if ($changes === []) {
            return 0;
        }

        foreach ($changes as [$field, $old, $new]) {
            PaymentChangeLog::create([
                'payment_id' => $payment->id,
                'user_id' => $by->id,
                'cash_cut_id' => $cut?->id,
                'field' => $field,
                'old_value' => $old === null ? null : (string) $old,
                'new_value' => $new === null ? null : (string) $new,
                'reason' => $reason,
                'after_close' => $cut !== null,
                'ip_address' => $ip,
            ]);
        }

        AuditLog::create([
            'user_id' => $by->id,
            'action' => $cut ? 'PAYMENT_EDIT_AFTER_CLOSE' : 'PAYMENT_EDIT',
            'study_id' => $payment->studies->first()?->id,
            'model_type' => Payment::class,
            'model_id' => $payment->id,
            'description' => sprintf(
                'Corrección del cobro #%d (nota %s)%s: %s.%s',
                $payment->id,
                $payment->receipt_folio ?? '—',
                $cut ? ' de un corte CERRADO' : '',
                implode(', ', array_map(fn ($c) => $c[0], $changes)),
                $reason ? " Motivo: {$reason}" : '',
            ),
            'old_values' => array_combine(array_map(fn ($c) => $c[0], $changes), array_map(fn ($c) => $c[1], $changes)),
            'new_values' => array_combine(array_map(fn ($c) => $c[0], $changes), array_map(fn ($c) => $c[2], $changes)),
            'ip_address' => $ip,
        ]);

        return count($changes);
    }

    /** Correcciones por forma de pago; nunca el monto. */
    private function applyTenders(Payment $payment, array $input, array &$changes): void
    {
        $labels = $this->catalog->labels();
        $serviceLabels = [];
        foreach ($payment->studies as $study) {
            foreach ($study->costs as $cost) {
                $serviceLabels[$study->id.':'.$cost->study_type_id] = $cost->studyType->name ?? 'Servicio';
            }
        }
        $coversChanged = false;
        $newCovers = [];

        foreach ($input as $row) {
            $tender = $payment->tenders->firstWhere('id', (int) ($row['id'] ?? 0));
            if (! $tender) {
                throw ValidationException::withMessages(['tenders' => 'Una de las formas de pago no pertenece a este cobro.']);
            }
            $tag = "forma #{$tender->id}";

            if (isset($row['method']) && $row['method'] !== $tender->method) {
                if (in_array(PaymentMethod::PUNTOS->value, [$tender->method, $row['method']], true)) {
                    throw ValidationException::withMessages(['tenders' => 'El canje de puntos no se cambia desde aquí: mueve el saldo de la tarjeta.']);
                }
                $method = PaymentMethod::tryFrom((string) $row['method']);
                if (! $method || ! $method->selectableInPos() || ! $this->catalog->isActive($method->value)) {
                    throw ValidationException::withMessages(['tenders' => 'Esa forma de pago no está disponible.']);
                }
                $changes[] = ["{$tag}.forma", $labels[$tender->method] ?? $tender->method, $labels[$method->value]];
                $tender->method = $method->value;
            }

            foreach (['card_last4' => 'últimos 4', 'card_bank' => 'banco', 'reference' => 'referencia'] as $field => $name) {
                if (! array_key_exists($field, $row)) {
                    continue;
                }
                $new = trim((string) $row[$field]) ?: null;
                if ($new !== $tender->{$field}) {
                    $changes[] = ["{$tag}.{$name}", $tender->{$field}, $new];
                    $tender->{$field} = $new;
                }
            }

            $current = TenderCoverRules::normalize($tender->covers->map(fn ($c) => $c->study_id.':'.$c->study_type_id)->all());
            $wanted = array_key_exists('covers', $row) ? TenderCoverRules::normalize($row['covers']) : $current;
            if ($wanted !== $current) {
                $coversChanged = true;
                $changes[] = [
                    "{$tag}.ampara",
                    implode(', ', array_map(fn ($k) => $serviceLabels[$k] ?? $k, $current)) ?: null,
                    implode(', ', array_map(fn ($k) => $serviceLabels[$k] ?? $k, $wanted)) ?: null,
                ];
            }
            $newCovers[$tender->id] = $wanted;

            if ($tender->isDirty()) {
                $tender->save();
            }
        }

        if ($coversChanged) {
            $all = $payment->tenders->map(fn ($t) => $newCovers[$t->id]
                ?? TenderCoverRules::normalize($t->covers->map(fn ($c) => $c->study_id.':'.$c->study_type_id)->all()))->all();
            if ($error = TenderCoverRules::check($all, array_keys($serviceLabels))) {
                throw ValidationException::withMessages(['tenders' => $error]);
            }
            foreach ($newCovers as $tenderId => $keys) {
                PaymentTenderCover::where('payment_tender_id', $tenderId)->delete();
                foreach ($keys as $key) {
                    [$studyId, $studyTypeId] = array_map('intval', explode(':', $key));
                    PaymentTenderCover::create(['payment_tender_id' => $tenderId, 'study_id' => $studyId, 'study_type_id' => $studyTypeId]);
                }
            }
        }

        // La forma dominante (vista rápida) sigue al renglón de mayor monto.
        $dominant = $payment->tenders->sortByDesc(fn ($t) => (float) $t->amount)->first();
        if ($dominant && $payment->payment_method !== $dominant->method) {
            $payment->payment_method = $dominant->method;
        }
    }
}

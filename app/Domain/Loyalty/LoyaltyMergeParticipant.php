<?php

namespace App\Domain\Loyalty;

use App\Domain\Loyalty\Services\LoyaltyService;
use App\Domain\Patients\Contracts\PatientMergeParticipant;
use App\Models\AuditLog;
use App\Models\LoyaltyCard;
use App\Models\LoyaltyPointMovement;
use App\Models\Patient;
use App\Models\PatientMerge;
use App\Models\PatientMergeItem;
use Illuminate\Support\Facades\Auth;

/**
 * La TARJETA DE CLIENTE FRECUENTE en la unificación de expedientes (config/patient_merge.php).
 * Corre dentro de la transacción de unificar / revertir: si lanza, no se unifica nada.
 *
 * Reglas (decididas con Pacientes):
 *  - Si el expediente final NO tiene tarjeta, RECIBE la del alias, reasignada con rastro: la
 *    tarjeta cambia de expediente y sus movimientos viajan con ella (el saldo no se toca). Hay una
 *    tarjeta por expediente (índice único), así que "la más antigua del alias" es la única.
 *  - Si el expediente final YA tiene tarjeta, CONSERVA LA SUYA: los puntos del alias pasan con dos
 *    ajustes con signo (− en la del alias, + en la del final) y la del alias queda INACTIVA, sin
 *    borrarse.
 *  - Nunca se editan saldos ni se borran movimientos, y ningún saldo queda negativo.
 *  - Revertir compensa con movimientos contrarios y reactiva la tarjeta del alias. Lo que el
 *    expediente final ya gastó de los puntos del alias no puede regresar sin dejarlo en negativo:
 *    regresa lo que quede.
 *
 * Todo lo que cambia se anota en la unificación (`recordItems`) y la reversión deshace eso.
 */
final class LoyaltyMergeParticipant implements PatientMergeParticipant
{
    public const CARDS = 'loyalty_cards';

    public const MOVEMENTS = 'loyalty_point_movements';

    /** Nota del renglón de una tarjeta reasignada; el número es el último movimiento antes de unificar. */
    private const REASSIGNED_NOTE = 'Tarjeta del alias reasignada al expediente final (último movimiento previo #%d).';

    private const DEACTIVATED_NOTE = 'Tarjeta del alias inactivada: el expediente final conserva la suya y recibe sus puntos.';

    public function __construct(private readonly LoyaltyService $loyalty) {}

    public function preview(Patient $source, Patient $target): array
    {
        $card = LoyaltyCard::where('patient_id', $source->id)->first();
        if (! $card) {
            return [];
        }

        $points = number_format($card->balance(), 2);
        $label = LoyaltyCard::where('patient_id', $target->id)->exists()
            ? "Puntos de cliente frecuente ({$points} pts, se suman a la tarjeta del expediente final)"
            : "Tarjeta de cliente frecuente ({$points} pts, pasa al expediente final)";

        return [['table' => self::CARDS, 'label' => $label, 'count' => 1]];
    }

    public function merge(PatientMerge $merge, Patient $source, Patient $target): void
    {
        $sourceCard = LoyaltyCard::where('patient_id', $source->id)->lockForUpdate()->first();
        if (! $sourceCard) {
            return;
        }
        $targetCard = LoyaltyCard::where('patient_id', $target->id)->lockForUpdate()->first();

        if (! $targetCard) {
            $lastMovement = (int) $sourceCard->movements()->max('id');
            $sourceCard->update(['patient_id' => $target->id]);
            $merge->recordItems(self::CARDS, [$sourceCard->id], PatientMergeItem::DIRECT, sprintf(self::REASSIGNED_NOTE, $lastMovement));
            $this->audit($target->id, $sourceCard, 'LOYALTY_CARD_REASSIGNED',
                "Unificación #{$merge->id}: la tarjeta de cliente frecuente #{$sourceCard->id} del expediente #{$source->id} pasa al #{$target->id} con su saldo de "
                .number_format($sourceCard->balance(), 2).' pts.');

            return;
        }

        $balance = $sourceCard->balance();
        $movementIds = [];
        if ($balance > 0) {
            $reason = "Unificación #{$merge->id}: expediente #{$source->id} → #{$target->id}";
            $movementIds[] = $this->loyalty->mergeAdjustment($sourceCard, -$balance, "Puntos pasados al expediente #{$target->id}", $reason)->id;
            $movementIds[] = $this->loyalty->mergeAdjustment($targetCard, $balance, "Puntos del expediente #{$source->id}", $reason)->id;
        }
        $sourceCard->update(['active' => false]);

        $merge->recordItems(self::CARDS, [$sourceCard->id], PatientMergeItem::DIRECT, self::DEACTIVATED_NOTE);
        if ($movementIds !== []) {
            $merge->recordItems(self::MOVEMENTS, $movementIds, PatientMergeItem::DIRECT, 'Ajuste por unificación.');
        }
        $this->audit($source->id, $sourceCard, 'LOYALTY_CARD_DEACTIVATED',
            "Unificación #{$merge->id}: la tarjeta #{$sourceCard->id} queda inactiva; sus ".number_format($balance, 2)
            ." pts pasan a la tarjeta #{$targetCard->id} del expediente #{$target->id}.");
    }

    public function revert(PatientMerge $merge): void
    {
        $reason = "Reversión de la unificación #{$merge->id}";

        foreach ($merge->pendingDirectIds(self::CARDS) as $cardId) {
            $card = LoyaltyCard::lockForUpdate()->find($cardId);
            if (! $card) {
                continue;
            }
            (int) $card->patient_id === (int) $merge->target_patient_id
                ? $this->revertReassigned($merge, $card, $reason)
                : $this->revertDeactivated($merge, $card, $reason);
            $merge->markItemsReverted(self::CARDS, [$cardId]);
        }
    }

    /** La tarjeta regresa al alias; lo que el expediente final ganó con ella después se queda allá. */
    private function revertReassigned(PatientMerge $merge, LoyaltyCard $card, string $reason): void
    {
        $sourceId = (int) $merge->source_patient_id;
        $targetId = (int) $merge->target_patient_id;

        // Una por expediente: si al alias le dieron otra tarjeta después, esta se queda donde está.
        if (LoyaltyCard::where('patient_id', $sourceId)->exists()) {
            $this->audit($targetId, $card, 'LOYALTY_CARD_REVERT_SKIPPED',
                "{$reason}: el expediente #{$sourceId} ya tiene otra tarjeta; la #{$card->id} se queda en el #{$targetId}.");

            return;
        }

        $note = (string) $merge->items()->where('table_name', self::CARDS)->where('record_id', $card->id)->value('note');
        $lastMovement = preg_match('/#(\d+)/', $note, $m) ? (int) $m[1] : 0;
        $after = round((float) $card->movements()->where('id', '>', $lastMovement)->sum('points'), 2);

        $card->update(['patient_id' => $sourceId]);

        if ($after > 0) {
            $this->loyalty->mergeAdjustment($card, -$after, "Puntos que el expediente #{$targetId} ganó después de unificar", $reason);
            $this->loyalty->mergeAdjustment($this->loyalty->ensureCard($targetId, 'unificacion'), $after,
                "Puntos ganados con la tarjeta #{$card->id} mientras estuvo unificada", $reason);
        }

        $this->audit($sourceId, $card, 'LOYALTY_CARD_REASSIGNED',
            "{$reason}: la tarjeta #{$card->id} regresa al expediente #{$sourceId}"
            .($after < 0 ? ' (el expediente #'.$targetId.' canjeó '.number_format(-$after, 2).' pts de ella mientras estuvo unificada)' : '').'.');
    }

    /** Reactiva la tarjeta del alias y le regresa sus puntos (hasta lo que el final aún tenga). */
    private function revertDeactivated(PatientMerge $merge, LoyaltyCard $card, string $reason): void
    {
        $movementIds = $merge->pendingDirectIds(self::MOVEMENTS);
        $incoming = LoyaltyPointMovement::whereIn('id', $movementIds)->where('points', '>', 0)->first();

        $card->update(['active' => true]);

        $returned = 0.0;
        if ($incoming) {
            $targetCard = $incoming->card;
            $returned = round(min((float) $incoming->points, $targetCard->balance()), 2);
            if ($returned > 0) {
                $this->loyalty->mergeAdjustment($targetCard, -$returned, "Puntos regresados al expediente #{$merge->source_patient_id}", $reason);
                $this->loyalty->mergeAdjustment($card, $returned, "Puntos regresados del expediente #{$merge->target_patient_id}", $reason);
            }
        }
        if ($movementIds !== []) {
            $merge->markItemsReverted(self::MOVEMENTS, $movementIds);
        }

        $this->audit((int) $merge->source_patient_id, $card, 'LOYALTY_CARD_REACTIVATED',
            "{$reason}: la tarjeta #{$card->id} se reactiva y recibe ".number_format($returned, 2).' pts'
            .($incoming && $returned < (float) $incoming->points ? ' (el resto ya se había canjeado en el expediente final)' : '').'.');
    }

    private function audit(int $patientId, LoyaltyCard $card, string $action, string $description): void
    {
        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $action,
            'patient_id' => $patientId,
            'model_type' => LoyaltyCard::class,
            'model_id' => $card->id,
            'description' => $description,
        ]);
    }
}

<?php

namespace App\Domain\Hl7\Outbound;

use App\Enums\StudyStatus;
use App\Models\Interpretation;
use App\Models\Study;
use Illuminate\Support\Facades\DB;

/**
 * Disparadores de la salida HL7, después de que la transacción se confirma (si se revierte, no sale
 * nada). Una falla al encolar nunca detiene la firma del informe ni el cambio de estado: se reporta.
 */
final class Hl7Observers
{
    /** Mientras se procesa un mensaje de entrada no se devuelve su propio cambio de estado al origen. */
    private static bool $inbound = false;

    public static function whileInbound(\Closure $fn): mixed
    {
        $prev = self::$inbound;
        self::$inbound = true;
        try {
            return $fn();
        } finally {
            self::$inbound = $prev;
        }
    }

    public static function register(): void
    {
        Interpretation::updated(function (Interpretation $i) {
            if (! Outbox::enabled() || ! $i->wasChanged('status') || (int) $i->status !== StudyStatus::APROBADO->value
                || $i->kind === 'practica' || ! $i->is_current) {
                return;
            }
            self::safely(fn () => app(Outbox::class)->reportApproved(Study::findOrFail($i->study_id)));
        });

        Study::updated(function (Study $s) {
            if (! Outbox::enabled() || self::$inbound || ! $s->wasChanged('status')) {
                return;
            }
            self::safely(fn () => app(Outbox::class)->statusChanged($s));
        });
    }

    /** Corre al confirmarse la transacción en curso (o ya, si no hay ninguna). */
    private static function safely(\Closure $fn): void
    {
        DB::afterCommit(function () use ($fn) {
            try {
                $fn();
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }
}

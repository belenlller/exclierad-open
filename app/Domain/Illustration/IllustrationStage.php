<?php

namespace App\Domain\Illustration;

/**
 * Etapas que se pueden ilustrar. Son etapas de la evolución TÍPICA de un tipo de hallazgo, no
 * estadios del caso de la paciente: nadie está pronosticando nada.
 */
enum IllustrationStage: string
{
    case INICIAL = 'inicial';
    case INTERMEDIA = 'intermedia';
    case AVANZADA = 'avanzada';

    public function label(): string
    {
        return match ($this) {
            self::INICIAL => 'Etapa inicial',
            self::INTERMEDIA => 'Etapa intermedia',
            self::AVANZADA => 'Etapa avanzada',
        };
    }

    /** Orden dentro del lote (1, 2, 3). */
    public function order(): int
    {
        return match ($this) {
            self::INICIAL => 1,
            self::INTERMEDIA => 2,
            self::AVANZADA => 3,
        };
    }
}

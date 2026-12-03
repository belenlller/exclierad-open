<?php

namespace App\Enums;

/**
 * Etapa de un caso de biopsia. NO se guarda: se DERIVA de los registros del caso
 * (BiopsyProcedure::stage()), así la etapa nunca se desincroniza de lo que realmente pasó
 * (misma idea que el cobro derivado de pagos). Cada etapa declara quién debe moverla.
 */
enum BiopsyStage: string
{
    case AGENDADA = 'agendada';
    case PREPROCEDIMIENTO = 'preprocedimiento';
    case TOMA = 'toma';
    case POR_ENVIAR = 'por_enviar';
    case EN_PATOLOGIA = 'en_patologia';
    case POR_CORRELACIONAR = 'por_correlacionar';
    case SEGUIMIENTO = 'seguimiento';
    case CERRADA = 'cerrada';
    case CANCELADA = 'cancelada';

    public function label(): string
    {
        return match ($this) {
            self::AGENDADA => 'Agendada',
            self::PREPROCEDIMIENTO => 'Preprocedimiento',
            self::TOMA => 'Toma de muestra',
            self::POR_ENVIAR => 'Por enviar a patología',
            self::EN_PATOLOGIA => 'En patología',
            self::POR_CORRELACIONAR => 'Resultado por correlacionar',
            self::SEGUIMIENTO => 'Seguimiento',
            self::CERRADA => 'Cerrada',
            self::CANCELADA => 'Cancelada',
        };
    }

    /** Puesto responsable de mover el caso a la siguiente etapa. */
    public function responsible(): string
    {
        return match ($this) {
            self::AGENDADA => 'Recepción',
            self::PREPROCEDIMIENTO, self::TOMA, self::POR_CORRELACIONAR => 'Radiólogo',
            self::POR_ENVIAR => 'Recepción',
            self::EN_PATOLOGIA => 'Laboratorio de patología',
            self::SEGUIMIENTO => 'Recepción',
            self::CERRADA, self::CANCELADA => '—',
        };
    }

    /** Siguiente paso esperado (texto operativo para la lista de trabajo). */
    public function nextStep(): string
    {
        return match ($this) {
            self::AGENDADA => 'Registrar el preprocedimiento',
            self::PREPROCEDIMIENTO => 'Firmar consentimiento y hacer la pausa de seguridad',
            self::TOMA => 'Registrar muestras y finalizar la nota',
            self::POR_ENVIAR => 'Enviar las muestras a patología',
            self::EN_PATOLOGIA => 'Capturar el resultado histopatológico',
            self::POR_CORRELACIONAR => 'Firmar la correlación radio-patológica',
            self::SEGUIMIENTO => 'Notificar al paciente y cumplir la recomendación',
            self::CERRADA, self::CANCELADA => 'Sin pendientes',
        };
    }

    /** Tono del badge (DESIGN-SYSTEM §3): estado, nunca decoración. */
    public function tone(): string
    {
        return match ($this) {
            self::AGENDADA, self::PREPROCEDIMIENTO, self::TOMA => 'sky',
            self::POR_ENVIAR, self::POR_CORRELACIONAR, self::SEGUIMIENTO => 'amber',
            self::EN_PATOLOGIA => 'teal',
            self::CERRADA => 'emerald',
            self::CANCELADA => 'rose',
        };
    }

    /** Catálogo para la UI (fuente única: Vue no duplica etiquetas). */
    public static function options(): array
    {
        return array_map(fn (self $s) => [
            'value' => $s->value,
            'label' => $s->label(),
            'responsible' => $s->responsible(),
            'tone' => $s->tone(),
        ], self::cases());
    }
}

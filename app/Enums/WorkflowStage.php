<?php

namespace App\Enums;

use App\Models\Study;

/**
 * Etapa del estudio en el flujo de la sala (cédula, numeral 80): citado, admitido, en proceso, terminado,
 * cancelado o diferido. No reemplaza a StudyStatus (que también lleva el ciclo del reporte): se deriva de
 * él y de los tiempos que deja ExamProgress, para que ninguna consulta existente cambie de sentido.
 *
 *  - CANCELADO: StudyStatus::CANCELADO.
 *  - DIFERIDO: cita AGENDADA con `deferred_at` (pospuesta sin fecha nueva; deja libre su horario).
 *  - CITADO: AGENDADO.
 *  - TERMINADO: adquisición completa (`exam_completed_at`) o el estudio ya pasó al ciclo del reporte.
 *  - EN_PROCESO: el técnico empezó la adquisición (`exam_started_at`).
 *  - ADMITIDO: el paciente llegó (registro de recepción) y aún no entra a la sala.
 */
enum WorkflowStage: string
{
    case CITADO = 'citado';
    case ADMITIDO = 'admitido';
    case EN_PROCESO = 'en_proceso';
    case TERMINADO = 'terminado';
    case CANCELADO = 'cancelado';
    case DIFERIDO = 'diferido';

    /** Estados del estudio que ya son del ciclo del reporte: la adquisición terminó. */
    private const REPORT_STATES = [
        StudyStatus::GENERADO, StudyStatus::EN_REVISION, StudyStatus::REVISADO, StudyStatus::APROBADO,
        StudyStatus::PARA_ENTREGA, StudyStatus::ENTREGADO, StudyStatus::RETRASO,
    ];

    public static function for(Study $study): self
    {
        $status = $study->status;

        return match (true) {
            $status === StudyStatus::CANCELADO => self::CANCELADO,
            $status === StudyStatus::AGENDADO && $study->deferred_at !== null => self::DIFERIDO,
            $status === StudyStatus::AGENDADO => self::CITADO,
            $study->exam_completed_at !== null || in_array($status, self::REPORT_STATES, true) => self::TERMINADO,
            $study->exam_started_at !== null => self::EN_PROCESO,
            default => self::ADMITIDO,
        };
    }

    /** Restringe una consulta de estudios a los que están en esa etapa (filtro de las listas). */
    public static function constrain(\Illuminate\Database\Eloquent\Builder $q, self $stage): \Illuminate\Database\Eloquent\Builder
    {
        $report = array_map(fn (StudyStatus $s) => $s->value, self::REPORT_STATES);
        $agendado = StudyStatus::AGENDADO->value;
        $cancelado = StudyStatus::CANCELADO->value;

        return match ($stage) {
            self::CANCELADO => $q->where('status', $cancelado),
            self::DIFERIDO => $q->where('status', $agendado)->whereNotNull('deferred_at'),
            self::CITADO => $q->where('status', $agendado)->whereNull('deferred_at'),
            self::TERMINADO => $q->whereNotIn('status', [$agendado, $cancelado])
                ->where(fn ($w) => $w->whereNotNull('exam_completed_at')->orWhereIn('status', $report)),
            self::EN_PROCESO => $q->whereNotIn('status', [$agendado, $cancelado, ...$report])
                ->whereNull('exam_completed_at')->whereNotNull('exam_started_at'),
            self::ADMITIDO => $q->whereNotIn('status', [$agendado, $cancelado, ...$report])
                ->whereNull('exam_completed_at')->whereNull('exam_started_at'),
        };
    }

    public function label(): string
    {
        return \App\Support\Terms::text('etapa.'.$this->value, match ($this) {
            self::CITADO => 'Citado',
            self::ADMITIDO => 'Admitido',
            self::EN_PROCESO => 'En sala',
            self::TERMINADO => 'Terminado',
            self::CANCELADO => 'Cancelado',
            self::DIFERIDO => 'Diferido',
        });
    }

    /** Ícono Lucide que la pantalla pinta junto a la etiqueta (el estado nunca se comunica solo con color). */
    public function icon(): string
    {
        return match ($this) {
            self::CITADO => 'CalendarClock',
            self::ADMITIDO => 'UserCheck',
            self::EN_PROCESO => 'ScanLine',
            self::TERMINADO => 'CircleCheck',
            self::CANCELADO => 'CircleX',
            self::DIFERIDO => 'CalendarX',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::CITADO => 'sky',
            self::ADMITIDO => 'teal',
            self::EN_PROCESO => 'sky',
            self::TERMINADO => 'emerald',
            self::CANCELADO => 'rose',
            self::DIFERIDO => 'amber',
        };
    }

    /** @return list<array{value: string, label: string, icon: string, tone: string}> */
    public static function options(): array
    {
        return array_map(fn (self $s) => ['value' => $s->value, 'label' => $s->label(), 'icon' => $s->icon(), 'tone' => $s->tone()], self::cases());
    }
}

<?php

namespace App\Enums;

use App\Models\Study;
use Illuminate\Database\Eloquent\Builder;

/**
 * Estado de la prueba con el vocabulario obligatorio de la matriz 2 (renglón 44): solicitado, citado,
 * admitido, comenzado, finalizado, dictado y aprobado (más cancelado). Es una lectura derivada de
 * StudyStatus y de los tiempos de sala que deja ExamProgress, igual que WorkflowStage: no se guarda ni cambia
 * ningún valor interno, así que reportes, HL7, MWL y bitácoras siguen viendo lo mismo.
 *
 *  - SOLICITADO: hay orden pero no cita: AGENDADO con `deferred_at` (pospuesta o recibida sin fecha).
 *  - CITADO: AGENDADO con fecha (o EN_ESPERA, dato heredado de llegada pendiente).
 *  - ADMITIDO: EN_PROCESO sin adquisición iniciada.
 *  - COMENZADO: EN_PROCESO con `exam_started_at` y sin `exam_completed_at`.
 *  - FINALIZADO: EN_PROCESO con la adquisición terminada y sin informe todavía.
 *  - DICTADO: hay informe guardado sin aprobar (EN_REVISION, REVISADO o GENERADO del sistema anterior).
 *  - APROBADO: informe aprobado, incluido lo que ya se entregó (APROBADO, RETRASO, PARA_ENTREGA, ENTREGADO).
 */
enum TestState: string
{
    case SOLICITADO = 'solicitado';
    case CITADO = 'citado';
    case ADMITIDO = 'admitido';
    case COMENZADO = 'comenzado';
    case FINALIZADO = 'finalizado';
    case DICTADO = 'dictado';
    case APROBADO = 'aprobado';
    case CANCELADO = 'cancelado';

    private const DICTATED = [StudyStatus::EN_REVISION, StudyStatus::REVISADO, StudyStatus::GENERADO];

    private const APPROVED = [StudyStatus::APROBADO, StudyStatus::RETRASO, StudyStatus::PARA_ENTREGA, StudyStatus::ENTREGADO];

    public static function for(Study $study): self
    {
        $status = $study->status;

        return match (true) {
            $status === StudyStatus::CANCELADO => self::CANCELADO,
            $status === StudyStatus::AGENDADO && $study->deferred_at !== null => self::SOLICITADO,
            in_array($status, [StudyStatus::AGENDADO, StudyStatus::EN_ESPERA], true) => self::CITADO,
            in_array($status, self::APPROVED, true) => self::APROBADO,
            in_array($status, self::DICTATED, true) => self::DICTADO,
            $study->exam_completed_at !== null => self::FINALIZADO,
            $study->exam_started_at !== null => self::COMENZADO,
            default => self::ADMITIDO,
        };
    }

    /** Restringe una consulta de estudios a los que están en ese estado (filtro de las listas). */
    public static function constrain(Builder $q, self $state): Builder
    {
        $values = fn (array $cases) => array_map(fn (StudyStatus $s) => $s->value, $cases);
        $agendado = StudyStatus::AGENDADO->value;
        $enProceso = StudyStatus::EN_PROCESO->value;

        return match ($state) {
            self::CANCELADO => $q->where('status', StudyStatus::CANCELADO->value),
            self::SOLICITADO => $q->where('status', $agendado)->whereNotNull('deferred_at'),
            self::CITADO => $q->where(fn ($w) => $w->where(fn ($a) => $a->where('status', $agendado)->whereNull('deferred_at'))
                ->orWhere('status', StudyStatus::EN_ESPERA->value)),
            self::APROBADO => $q->whereIn('status', $values(self::APPROVED)),
            self::DICTADO => $q->whereIn('status', $values(self::DICTATED)),
            self::FINALIZADO => $q->where('status', $enProceso)->whereNotNull('exam_completed_at'),
            self::COMENZADO => $q->where('status', $enProceso)->whereNull('exam_completed_at')->whereNotNull('exam_started_at'),
            self::ADMITIDO => $q->where('status', $enProceso)->whereNull('exam_completed_at')->whereNull('exam_started_at'),
        };
    }

    /** Orden del flujo (cancelado al final), para ordenar la lista y pintar la línea de pasos. */
    public function position(): int
    {
        return array_search($this, self::cases(), true);
    }

    public function label(): string
    {
        return \App\Support\Terms::text('prueba.'.$this->value, match ($this) {
            self::SOLICITADO => 'Solicitado',
            self::CITADO => 'Citado',
            self::ADMITIDO => 'Admitido',
            self::COMENZADO => 'Comenzado',
            self::FINALIZADO => 'Finalizado',
            self::DICTADO => 'Dictado',
            self::APROBADO => 'Aprobado',
            self::CANCELADO => 'Cancelado',
        });
    }

    /** Ícono Lucide junto a la etiqueta (el estado nunca se comunica solo con color). */
    public function icon(): string
    {
        return match ($this) {
            self::SOLICITADO => 'FilePlus',
            self::CITADO => 'CalendarClock',
            self::ADMITIDO => 'UserCheck',
            self::COMENZADO => 'ScanLine',
            self::FINALIZADO => 'CircleCheck',
            self::DICTADO => 'Mic',
            self::APROBADO => 'BadgeCheck',
            self::CANCELADO => 'CircleX',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::SOLICITADO => 'neutral',
            self::CITADO => 'sky',
            self::ADMITIDO => 'teal',
            self::COMENZADO => 'sky',
            self::FINALIZADO => 'amber',
            self::DICTADO => 'teal',
            self::APROBADO => 'emerald',
            self::CANCELADO => 'rose',
        };
    }

    /** @return array{value: string, label: string, icon: string, tone: string, position: int} */
    public function toArray(): array
    {
        return ['value' => $this->value, 'label' => $this->label(), 'icon' => $this->icon(), 'tone' => $this->tone(), 'position' => $this->position()];
    }

    /** @return list<array{value: string, label: string, icon: string, tone: string, position: int}> */
    public static function options(): array
    {
        return array_map(fn (self $s) => $s->toArray(), self::cases());
    }

    /**
     * Pasos del flujo que le tocan a cada puesto (renglón 40, línea de pasos por usuario). Recepción solicita,
     * cita y admite; el técnico comienza y finaliza; el radiólogo dicta y aprueba; el residente dicta y su
     * superior aprueba; el médico referente solicita. El Administrador ve todos los pasos como suyos.
     *
     * @return list<self>
     */
    public static function stepsFor(?UserRole $role): array
    {
        return match ($role) {
            UserRole::ADMIN => self::flow(),
            UserRole::RECEPCION, UserRole::CAPTURISTA, UserRole::ADMINISTRATIVO => [self::SOLICITADO, self::CITADO, self::ADMITIDO],
            UserRole::TECNICO => [self::COMENZADO, self::FINALIZADO],
            UserRole::MEDICO, UserRole::RADIOLOGO_MAESTRO, UserRole::DOCTOR_EXTERNO => [self::DICTADO, self::APROBADO],
            UserRole::RADIOLOGO_RESIDENTE => [self::DICTADO],
            UserRole::DOCTOR => [self::SOLICITADO],
            default => [],
        };
    }

    /** Los siete estados obligatorios del flujo, en orden (sin cancelado). @return list<self> */
    public static function flow(): array
    {
        return array_values(array_filter(self::cases(), fn (self $s) => $s !== self::CANCELADO));
    }
}

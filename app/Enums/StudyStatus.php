<?php

namespace App\Enums;

enum StudyStatus: int
{
    case EN_PROCESO = 1;
    case GENERADO = 2;
    case PARA_ENTREGA = 3;
    case ENTREGADO = 4;
    case RETRASO = 5;
    case CANCELADO = 6;
    case EN_ESPERA = 7;
    case AGENDADO = 8;
    case EN_REVISION = 9;
    case REVISADO = 10;
    case APROBADO = 11;

    /** Etiqueta del estado; la terminología de la instancia puede sustituirla (estado.<valor>). */
    public function label(): string
    {
        return \App\Support\Terms::text('estado.'.$this->value, $this->defaultLabel());
    }

    private function defaultLabel(): string
    {
        return match($this) {
            self::EN_PROCESO => 'En proceso',
            self::GENERADO => 'Generado',
            self::PARA_ENTREGA => 'Para entrega',
            self::ENTREGADO => 'Entregado',
            self::RETRASO => 'Retraso',
            self::CANCELADO => 'Cancelado',
            self::EN_ESPERA => 'En espera',
            self::AGENDADO => 'Agendado',
            self::EN_REVISION => 'En revisión',
            self::REVISADO => 'Revisado',
            self::APROBADO => 'Aprobado',
        };
    }

    /**
     * Transiciones permitidas: la máquina acordada el 2026-06-24 (migración
     * study_status_cleanup_and_cancel), tal como ya la aplican los controladores:
     *  - AGENDADO → EN_PROCESO (recepción registra / el médico abre el estudio).
     *  - Estados de trabajo previos a aprobar → EN_REVISION, REVISADO o APROBADO
     *    (InterpretationController::PRE_APPROVAL_STATES).
     *  - APROBADO → RETRASO (studies:flag-overdue) o ENTREGADO; RETRASO → ENTREGADO.
     *  - CANCELADO desde cualquier estado salvo ENTREGADO. EN_ESPERA solo vive en datos heredados.
     *  - GENERADO y PARA_ENTREGA quedaron fuera del flujo: solo se cancelan.
     * Hoy la consulta Biopsias (BiopsyStudySync); los demás controladores aún no la usan.
     */
    public function transitions(): array
    {
        $towardApproval = [self::EN_REVISION, self::REVISADO, self::APROBADO, self::CANCELADO];

        return match ($this) {
            self::AGENDADO, self::EN_ESPERA => [self::EN_PROCESO, ...$towardApproval],
            self::EN_PROCESO => $towardApproval,
            self::EN_REVISION => [self::REVISADO, self::APROBADO, self::CANCELADO],
            self::REVISADO => [self::EN_REVISION, self::APROBADO, self::CANCELADO],
            self::APROBADO => [self::RETRASO, self::ENTREGADO, self::CANCELADO],
            self::RETRASO => [self::ENTREGADO, self::CANCELADO],
            self::GENERADO, self::PARA_ENTREGA => [self::CANCELADO],
            self::ENTREGADO, self::CANCELADO => [],
        };
    }

    /** Estados de trabajo antes del reporte firmado: lo que cuenta como «pendiente de interpretar». */
    public static function awaitingReport(): array
    {
        return [self::EN_PROCESO, self::EN_ESPERA, self::EN_REVISION, self::REVISADO, self::GENERADO];
    }

    public function canTransitionTo(self $to): bool
    {
        return in_array($to, $this->transitions(), true);
    }
}

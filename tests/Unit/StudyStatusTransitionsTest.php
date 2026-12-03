<?php

namespace Tests\Unit;

use App\Enums\StudyStatus as S;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Máquina de estados del estudio (acordada el 2026-06-24, migración study_status_cleanup_and_cancel):
 * la tabla COMPLETA, las 121 parejas (desde, hacia), permitidas y prohibidas.
 *
 * La tabla esperada se escribe aquí a mano a partir de lo que ya aplican los controladores, para que un
 * cambio en StudyStatus::transitions() no pase sin decidirse:
 *  - AGENDADO → EN_PROCESO: recepción registra (WorklistController::update) o el médico abre el estudio
 *    (InterpretationController::open, AgendaQxController).
 *  - Estados de trabajo previos a aprobar (InterpretationController::PRE_APPROVAL_STATES: AGENDADO,
 *    EN_PROCESO, EN_ESPERA, REVISADO, EN_REVISION) → EN_REVISION (borrador oficial), REVISADO (práctica
 *    del residente) o APROBADO (aprobación). Biopsias usa EN_PROCESO → APROBADO al firmar la correlación.
 *  - APROBADO → RETRASO (studies:flag-overdue) o ENTREGADO; RETRASO → ENTREGADO (WorklistController::deliver).
 *  - CANCELADO desde cualquier estado salvo ENTREGADO (InterpretationController::cancel). Sin salida.
 *  - EN_ESPERA salió del flujo (datos heredados → AGENDADO); solo puede salir hacia adelante.
 *  - GENERADO y PARA_ENTREGA: fuera del flujo acordado; solo se cancelan.
 *  - Un estado nunca «transiciona» a sí mismo.
 */
class StudyStatusTransitionsTest extends TestCase
{
    /** Tabla esperada: desde → estados a los que SÍ puede pasar. Todo lo demás está prohibido. */
    private const EXPECTED = [
        'AGENDADO' => ['EN_PROCESO', 'EN_REVISION', 'REVISADO', 'APROBADO', 'CANCELADO'],
        'EN_ESPERA' => ['EN_PROCESO', 'EN_REVISION', 'REVISADO', 'APROBADO', 'CANCELADO'],
        'EN_PROCESO' => ['EN_REVISION', 'REVISADO', 'APROBADO', 'CANCELADO'],
        'EN_REVISION' => ['REVISADO', 'APROBADO', 'CANCELADO'],
        'REVISADO' => ['EN_REVISION', 'APROBADO', 'CANCELADO'],
        'APROBADO' => ['RETRASO', 'ENTREGADO', 'CANCELADO'],
        'RETRASO' => ['ENTREGADO', 'CANCELADO'],
        'GENERADO' => ['CANCELADO'],
        'PARA_ENTREGA' => ['CANCELADO'],
        'ENTREGADO' => [],
        'CANCELADO' => [],
    ];

    public static function pairs(): iterable
    {
        foreach (S::cases() as $from) {
            foreach (S::cases() as $to) {
                $allowed = in_array($to->name, self::EXPECTED[$from->name], true);
                yield "{$from->name} → {$to->name}".($allowed ? ' (permitida)' : ' (prohibida)') => [$from, $to, $allowed];
            }
        }
    }

    #[DataProvider('pairs')]
    public function test_cada_pareja_de_estados(S $from, S $to, bool $allowed): void
    {
        $this->assertSame($allowed, $from->canTransitionTo($to));
    }

    public function test_la_tabla_esperada_cubre_todos_los_estados_del_enum(): void
    {
        $this->assertEqualsCanonicalizing(array_map(fn (S $s) => $s->name, S::cases()), array_keys(self::EXPECTED));
        foreach (S::cases() as $from) {
            $this->assertEqualsCanonicalizing(self::EXPECTED[$from->name], array_map(fn (S $s) => $s->name, $from->transitions()), $from->name);
            $this->assertFalse($from->canTransitionTo($from), "{$from->name} no transiciona a sí mismo.");
        }
    }
}

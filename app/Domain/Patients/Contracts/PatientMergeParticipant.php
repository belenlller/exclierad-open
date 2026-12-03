<?php

namespace App\Domain\Patients\Contracts;

use App\Models\Patient;
use App\Models\PatientMerge;

/**
 * Punto de extensión de la unificación de expedientes para módulos que guardan datos propios del
 * paciente fuera de las tablas que mueve PatientMergeService (p. ej. la tarjeta de puntos de Caja).
 *
 * Cómo se conecta: una clase que implemente esta interfaz y se agregue a
 * `config/patient_merge.php` → `participants`. El servicio la resuelve del contenedor y la llama
 * DENTRO de la misma transacción de unificar/revertir: si lanza una excepción, no se unifica nada.
 *
 * Reglas para la tarjeta de puntos (loyalty_cards / loyalty_point_movements), acordadas para cuando
 * Caja la integre:
 *  - Los puntos del alias se SUMAN al expediente final con un movimiento de ajuste (nunca editando
 *    saldos a mano ni borrando movimientos); el saldo nunca queda negativo.
 *  - Al final queda UNA tarjeta en el expediente final: conserva la suya, o recibe la más antigua
 *    de las dos (si solo el alias tiene tarjeta, esa se reasigna al final). La que no queda se marca
 *    inactiva, no se borra. (Lectura de la regla "conserva su tarjeta o recibe la más antigua":
 *    confirmar con Caja si, teniendo ambas, gana siempre la del final o siempre la más antigua.)
 *  - Todo lo que cambie se anota con `$merge->recordItems(tabla, ids)` para que `revert()` regrese
 *    exactamente eso (los movimientos de ajuste se compensan con otro movimiento, no se borran).
 */
interface PatientMergeParticipant
{
    /**
     * Qué movería (para el resumen previo de la ventana de unificar). Si el participante no implementa
     * SummarizesPatientMerge, esto mismo, tomado justo antes de merge(), queda en el resumen guardado
     * de la unificación (pestaña "Unificaciones"); por eso debe calcularse sin efectos.
     *
     * @return array<int, array{table: string, label: string, count: int}>
     */
    public function preview(Patient $source, Patient $target): array;

    /** Mueve/ajusta sus registros del alias al expediente final y los anota en $merge. */
    public function merge(PatientMerge $merge, Patient $source, Patient $target): void;

    /** Deshace exactamente lo anotado en $merge por este participante. */
    public function revert(PatientMerge $merge): void;
}

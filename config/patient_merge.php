<?php

/*
 * Unificación de expedientes duplicados (App\Domain\Patients\Services\PatientMergeService).
 */
return [
    /*
     * Participantes externos: clases que implementan
     * App\Domain\Patients\Contracts\PatientMergeParticipant y mueven datos propios del paciente
     * dentro de la misma transacción (ver las reglas de la tarjeta de puntos en la interfaz).
     * Caja: la tarjeta de cliente frecuente (loyalty_cards / loyalty_point_movements).
     */
    'participants' => [
        \App\Domain\Loyalty\LoyaltyMergeParticipant::class,
        // Worklist DICOM (IHE PIR): reescribe lo pendiente con el expediente vigente.
        \App\Domain\Pacs\Worklist\WorklistMergeParticipant::class,
    ],
];

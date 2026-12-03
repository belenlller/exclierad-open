<?php

namespace App\Domain\Hl7\Outbound;

use App\Domain\Hl7\MessageBuilder;
use App\Enums\StudyStatus;
use App\Models\Hl7Endpoint;
use App\Models\Hl7Order;
use App\Models\Study;

/**
 * ORM^O01 de cambio de estado de una orden que llegó por HL7: ORC-1 SC (o OC al cancelar) y ORC-5 con
 * el estado de la tabla 0038 (SC agendada, IP en proceso, CM terminada, CA cancelada).
 */
final class OrmStatusBuilder
{
    /** Estado del estudio → ORC-5 (tabla HL7 0038). */
    public static function orderStatus(StudyStatus $s): string
    {
        return match ($s) {
            StudyStatus::AGENDADO, StudyStatus::EN_ESPERA => 'SC',
            StudyStatus::EN_PROCESO, StudyStatus::EN_REVISION, StudyStatus::REVISADO, StudyStatus::GENERADO, StudyStatus::PARA_ENTREGA => 'IP',
            StudyStatus::APROBADO, StudyStatus::RETRASO, StudyStatus::ENTREGADO => 'CM',
            StudyStatus::CANCELADO => 'CA',
        };
    }

    public function build(Study $study, Hl7Order $order, Hl7Endpoint $to, string $controlId): string
    {
        $study->loadMissing(['patient', 'doctor', 'studyTypes']);
        $order->loadMissing('endpoint');
        $status = self::orderStatus($study->status);
        $type = $study->studyTypes->first();
        $doctor = Segments::person($study->doctor?->professional_id, $study->doctor?->name);

        $b = new MessageBuilder;
        $b->segment('MSH', Segments::msh($to, ['ORM', 'O01', 'ORM_O01'], $controlId));
        $b->segment('PID', Segments::pid($study->patient));
        $b->segment('PV1', Segments::pv1());
        $b->segment('ORC', [
            1 => $status === 'CA' ? 'OC' : 'SC',
            2 => Segments::placer($order),
            3 => Segments::filler($study),
            5 => $status,
            9 => now()->format('YmdHis'),
            12 => $doctor,
            16 => $status === 'CA' && $study->cancel_reason ? [null, mb_substr((string) $study->cancel_reason, 0, 200)] : null,
        ]);
        $b->segment('OBR', [
            1 => '1',
            2 => Segments::placer($order),
            3 => Segments::filler($study),
            4 => $type ? Segments::service($type, $order, $to) : null,
            7 => $study->study_date?->format('YmdHis'),
            16 => $doctor,
            25 => match ($status) {
                'CM' => 'F',
                'CA' => 'X',
                'IP' => 'I',
                default => 'S',
            },
        ]);

        return $b->build();
    }
}

<?php

namespace App\Domain\Hl7\Outbound;

use App\Enums\StudyStatus;
use App\Models\Hl7Endpoint;
use App\Models\Hl7Message;
use App\Models\Hl7Order;
use App\Models\Study;

/**
 * Encola los mensajes de salida: un renglón `pending` en hl7_messages por cada destino suscrito al
 * evento. Lo manda después el despachador (`hl7:enviar`), así una caída del destino no detiene la
 * firma del informe ni el cambio de estado.
 */
final class Outbox
{
    public function __construct(
        private readonly OruBuilder $oru,
        private readonly OrmStatusBuilder $orm,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('hl7.enabled');
    }

    /**
     * Informe aprobado: ORU^R01 cuando cada servicio con informe del estudio está aprobado (el mismo
     * momento en que el estudio pasa a APROBADO); una versión corregida posterior sale con estado C.
     *
     * @return list<Hl7Message>
     */
    public function reportApproved(Study $study): array
    {
        if (! self::enabled()) {
            return [];
        }
        $study->refresh()->load(['studyTypes', 'interpretations' => fn ($q) => $q->where('kind', '!=', 'practica')->where('is_current', true)->with('studyType')]);
        if (! in_array($study->status, [StudyStatus::APROBADO, StudyStatus::RETRASO, StudyStatus::ENTREGADO], true)) {
            return [];
        }
        if (OruBuilder::approvedReports($study)->isEmpty()) {
            return [];
        }

        $out = [];
        foreach ($this->destinations('ORU') as $to) {
            $id = Segments::controlId();
            $out[] = $this->queue($to, 'ORU^R01', $id, $this->oru->build($study, $to, $id), $study);
        }

        return $out;
    }

    /** Cambio de estado de un estudio que nació de una orden HL7: ORM^O01 (SC / OC). @return list<Hl7Message> */
    public function statusChanged(Study $study): array
    {
        if (! self::enabled()) {
            return [];
        }
        $order = Hl7Order::with('endpoint')->where('study_id', $study->id)->first();
        if ($order === null) {
            return [];
        }
        $out = [];
        foreach ($this->destinations('ORM') as $to) {
            $id = Segments::controlId();
            $out[] = $this->queue($to, 'ORM^O01', $id, $this->orm->build($study, $order, $to, $id), $study);
        }

        return $out;
    }

    /** @return \Illuminate\Support\Collection<int, Hl7Endpoint> */
    private function destinations(string $event)
    {
        return Hl7Endpoint::where('direction', Hl7Endpoint::OUTBOUND)->where('enabled', true)->orderBy('id')->get()
            ->filter(fn (Hl7Endpoint $e) => $e->wants($event))->values();
    }

    private function queue(Hl7Endpoint $to, string $type, string $controlId, string $payload, Study $study): Hl7Message
    {
        return Hl7Message::create([
            'endpoint_id' => $to->id,
            'direction' => Hl7Message::OUT,
            'message_type' => $type,
            'control_id' => $controlId,
            'status' => Hl7Message::PENDING,
            'attempts' => 0,
            'next_attempt_at' => now(),
            'payload' => $payload,
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
        ]);
    }
}

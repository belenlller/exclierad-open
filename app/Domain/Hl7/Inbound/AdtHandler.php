<?php

namespace App\Domain\Hl7\Inbound;

use App\Domain\Hl7\Hl7Exception;
use App\Domain\Hl7\Message;
use App\Domain\Hl7\Segment;
use App\Domain\Patients\Services\PatientMergeService;
use App\Models\Hl7Endpoint;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * ADT de entrada:
 *  - A01 / A04 / A05 / A28: alta (o actualización si el expediente ya existe).
 *  - A08 / A31: actualización de datos (si no existe, se da de alta).
 *  - A40: fusión. PID = expediente que sobrevive; MRG-1 = el que desaparece. Se hace con la
 *    unificación de expedientes existente (el absorbido queda como alias, nada se borra). Solo si el
 *    origen tiene `allow_merge`.
 */
final class AdtHandler
{
    public const CREATE = ['A01', 'A04', 'A05', 'A28'];

    public const UPDATE = ['A08', 'A31'];

    public const MERGE = ['A40'];

    public function __construct(
        private readonly PatientSync $patients,
        private readonly PatientMergeService $merges,
    ) {}

    public static function supports(string $event): bool
    {
        return in_array($event, [...self::CREATE, ...self::UPDATE, ...self::MERGE], true);
    }

    public function handle(Message $msg, Hl7Endpoint $origin): InboundResult
    {
        $event = $msg->get('MSH-9.2') ?: $msg->get('EVN-1');
        if (in_array($event, self::MERGE, true)) {
            return $this->merge($msg, $origin);
        }

        $pid = $msg->segment('PID') ?? throw new Hl7Exception('Falta el segmento PID.', 'AE', '100', 'PID');
        [$patient, $created] = $this->patients->upsert($pid, $origin, $origin->system_user_id, 'ADT^'.$event);

        return new InboundResult($patient->id, null, $created ? 'Expediente creado.' : 'Expediente actualizado.');
    }

    private function merge(Message $msg, Hl7Endpoint $origin): InboundResult
    {
        // Unificar mueve estudios de un expediente a otro: solo los orígenes con ese permiso (H1, revisión 2.0).
        if (! $origin->allow_merge) {
            throw new Hl7Exception("El origen «{$origin->name}» no tiene permiso para unificar expedientes (ADT^A40).", 'AR', '207', 'MSH-9');
        }
        $user = $origin->system_user_id ? User::find($origin->system_user_id) : null;
        if ($user === null) {
            throw new Hl7Exception('El origen no tiene usuario de integración para registrar la unificación.', 'AE', '207');
        }

        $notes = [];
        $last = null;
        // Grupo PATIENT repetible: cada PID seguido de su MRG.
        $current = null;
        foreach ($msg->all() as $seg) {
            if ($seg->name === 'PID') {
                $current = $seg;
            } elseif ($seg->name === 'MRG') {
                if ($current === null) {
                    throw new Hl7Exception('MRG sin PID que lo anteceda.', 'AE', '100', 'MRG');
                }
                [$last, $note] = $this->mergePair($current, $seg, $origin, $user);
                $notes[] = $note;
            }
        }
        if ($notes === []) {
            throw new Hl7Exception('A40 sin segmento MRG.', 'AE', '100', 'MRG');
        }

        return new InboundResult($last?->id, null, implode(' ', $notes));
    }

    /** @return array{0: Patient, 1: string} */
    private function mergePair(Segment $pid, Segment $mrg, Hl7Endpoint $origin, User $user): array
    {
        $priorIds = $this->patients->identifiers($mrg->components(1), $origin, $mrg, 1);
        if ($priorIds === []) {
            throw new Hl7Exception('MRG-1 sin identificador anterior.', 'AE', '101', 'MRG-1');
        }
        $source = $this->patients->find($priorIds);
        if ($source === null) {
            throw new Hl7Exception('No existe el expediente indicado en MRG-1.', 'AE', '204', 'MRG-1');
        }

        $survivorIds = $this->patients->identifiers($pid->components(3), $origin, $pid, 3);
        $target = $this->patients->find($survivorIds);

        if ($target === null) {
            // El sobreviviente no existe aquí: es un cambio de número; el expediente se queda y
            // recibe el identificador nuevo.
            $this->patients->apply($source, $this->patients->demographics($pid), $origin, $user->id, 'ADT^A40');
            $this->patients->remember($source, $survivorIds, $origin);

            return [$source, "Expediente #{$source->id} recibió el identificador nuevo."];
        }

        if ($source->id === $target->id) {
            return [$target, "Ya estaban unificados en #{$target->id}."];
        }

        try {
            $this->merges->merge($source, $target, $user, "HL7 ADT^A40 desde «{$origin->name}»");
        } catch (ValidationException $e) {
            throw new Hl7Exception('No se pudo unificar: '.collect($e->errors())->flatten()->first(), 'AE', '207');
        }
        $this->patients->apply($target, $this->patients->demographics($pid), $origin, $user->id, 'ADT^A40');

        return [$target, "Expediente #{$source->id} unificado en #{$target->id}."];
    }
}

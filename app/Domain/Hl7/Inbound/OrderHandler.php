<?php

namespace App\Domain\Hl7\Inbound;

use App\Domain\Agenda\AgendaSlotGuard;
use App\Domain\Hl7\Hl7Exception;
use App\Domain\Hl7\Message;
use App\Domain\Hl7\Segment;
use App\Enums\StudyStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\Hl7Endpoint;
use App\Models\Hl7Order;
use App\Models\Hl7ServiceCode;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Study;
use App\Models\StudyType;
use App\Services\StudyCostService;
use Carbon\Carbon;

/**
 * Órdenes de entrada (ORM^O01 y OMI^O23). Cada par ORC/OBR es una solicitud: crea un estudio AGENDADO
 * en la unidad del origen, con su servicio, el médico que la pide y su número de orden del solicitante.
 *  - ORC-1 NW: orden nueva (si ya existe con ese número, se actualiza: el reenvío no duplica).
 *  - ORC-1 XO: cambio de fecha, médico o notas.
 *  - ORC-1 CA / OC / DC: cancelación (no si ya se entregó).
 *  - ORC-1 SC / SN y demás: se acusan sin cambios.
 */
final class OrderHandler
{
    public const TYPES = ['ORM^O01', 'OMI^O23'];

    public function __construct(
        private readonly PatientSync $patients,
        private readonly StudyCostService $costs,
    ) {}

    public function handle(Message $msg, Hl7Endpoint $origin): InboundResult
    {
        $pid = $msg->segment('PID') ?? throw new Hl7Exception('Falta el segmento PID.', 'AE', '100', 'PID');
        [$patient] = $this->patients->upsert($pid, $origin, $origin->system_user_id, $msg->type());

        $groups = $this->groups($msg);
        if ($groups === []) {
            throw new Hl7Exception('La orden no trae ORC ni OBR.', 'AE', '100', 'ORC');
        }

        $notes = [];
        $studyId = null;
        foreach ($groups as $g) {
            [$studyId, $note] = $this->apply($g, $patient, $origin, $msg->type());
            $notes[] = $note;
        }

        return new InboundResult($patient->id, $studyId, implode(' ', $notes));
    }

    /** @return list<array{orc: ?Segment, obr: ?Segment, tq1: ?Segment, nte: list<string>}> */
    private function groups(Message $msg): array
    {
        $groups = [];
        $i = -1;
        foreach ($msg->all() as $seg) {
            switch ($seg->name) {
                case 'ORC':
                    $groups[++$i] = ['orc' => $seg, 'obr' => null, 'tq1' => null, 'nte' => []];
                    break;
                case 'OBR':
                    if ($i < 0 || $groups[$i]['obr'] !== null) {
                        $groups[++$i] = ['orc' => null, 'obr' => null, 'tq1' => null, 'nte' => []];
                    }
                    $groups[$i]['obr'] = $seg;
                    break;
                case 'TQ1':
                    if ($i >= 0) {
                        $groups[$i]['tq1'] = $seg;
                    }
                    break;
                case 'NTE':
                    if ($i >= 0 && trim($seg->get(3)) !== '') {
                        $groups[$i]['nte'][] = trim($seg->get(3));
                    }
                    break;
            }
        }

        return array_values($groups);
    }

    /** @return array{0: ?int, 1: string} */
    private function apply(array $g, Patient $patient, Hl7Endpoint $origin, string $type): array
    {
        /** @var ?Segment $orc */
        $orc = $g['orc'];
        /** @var ?Segment $obr */
        $obr = $g['obr'];
        $control = strtoupper(trim($orc?->get(1) ?? '')) ?: 'NW';
        $placer = trim($orc?->get(2) ?? '') ?: trim($obr?->get(2) ?? '');
        if ($placer === '') {
            throw new Hl7Exception('Falta el número de orden del solicitante (ORC-2 u OBR-2).', 'AE', '101', 'ORC-2');
        }
        $order = Hl7Order::where('endpoint_id', $origin->id)->where('placer_order_number', $placer)->first();

        if (in_array($control, ['CA', 'OC', 'DC', 'CR', 'OD'], true)) {
            return $this->cancel($order, $placer, $origin, $g);
        }
        if (in_array($control, ['NW', 'XO', 'RO'], true)) {
            if ($obr === null) {
                throw new Hl7Exception('Falta OBR en la orden.', 'AE', '100', 'OBR');
            }
            if ($order !== null) {
                return $this->update($order, $g, $origin, $control);
            }
            if ($control === 'XO') {
                throw new Hl7Exception("No existe la orden {$placer} para cambiarla.", 'AE', '204', 'ORC-2');
            }

            return $this->create($g, $patient, $origin, $placer);
        }

        // SC, SN, OK…: estados que nos informan; no cambian nada aquí.
        return [$order?->study_id, "Orden {$placer}: control {$control} sin cambios."];
    }

    /** @return array{0: int, 1: string} */
    private function create(array $g, Patient $patient, Hl7Endpoint $origin, string $placer): array
    {
        /** @var Segment $obr */
        $obr = $g['obr'];
        $branch = $origin->default_branch_id ? Branch::find($origin->default_branch_id) : null;
        if ($branch === null) {
            throw new Hl7Exception('El origen no tiene unidad asignada para recibir órdenes.', 'AE', '207');
        }
        $studyType = $this->studyType($obr, $origin);
        if ($branch->notOffered([$studyType->id]) !== []) {
            throw new Hl7Exception("La unidad no ofrece el servicio «{$studyType->name}».", 'AE', '103', 'OBR-4');
        }

        $payerId = $origin->default_payer_id
            ?? (Payer::where('name', 'Público en General')->first() ?? Payer::where('active', true)->first() ?? Payer::first())?->id
            ?? throw new Hl7Exception('No hay dependencia (pagador) para la orden.', 'AE', '207');

        $start = $this->when($g);
        $study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => $branch->id,
            'payer_id' => $payerId,
            'doctor_id' => $this->doctor($g)?->id,
            'study_date' => $start,
            'scheduled_end' => AgendaSlotGuard::proposedEnd($start, [$studyType->id]),
            'status' => StudyStatus::AGENDADO,
            'notes' => $this->notes($g, $placer, $origin),
        ]);
        $study->studyTypes()->attach($studyType->id);
        $this->costs->build($study, [$studyType->id], (int) $payerId);

        Hl7Order::create([
            'study_id' => $study->id,
            'endpoint_id' => $origin->id,
            'placer_order_number' => mb_substr($placer, 0, 80),
            'placer_group_number' => mb_substr(trim($g['orc']?->get(4) ?? ''), 0, 80) ?: null,
            'service_code' => mb_substr($obr->get(4, 1), 0, 80) ?: null,
            'service_text' => mb_substr($obr->get(4, 2), 0, 200) ?: null,
            'last_control' => 'NW',
        ]);

        AuditLog::create([
            'user_id' => $origin->system_user_id,
            'action' => 'HL7_ORDER_RECEIVED',
            'description' => "Orden {$placer} recibida por HL7 desde «{$origin->name}»: {$studyType->name}, agendada para el ".$start->format('d-m-Y H:i').'.',
            'patient_id' => $patient->id,
            'study_id' => $study->id,
        ]);

        return [$study->id, "Orden {$placer}: estudio #{$study->id} creado."];
    }

    /** @return array{0: int, 1: string} */
    private function update(Hl7Order $order, array $g, Hl7Endpoint $origin, string $control): array
    {
        $study = $order->study;
        if (in_array($study->status, [StudyStatus::CANCELADO, StudyStatus::ENTREGADO], true)) {
            throw new Hl7Exception("La orden {$order->placer_order_number} ya está {$study->status->label()}.", 'AE', '207', 'ORC-1');
        }
        $changes = [];
        // La fecha solo se mueve mientras el estudio no ha empezado.
        if ($study->status === StudyStatus::AGENDADO && $this->hasTiming($g)) {
            $start = $this->when($g);
            if (! $study->study_date?->equalTo($start)) {
                $changes['study_date'] = $start;
                $changes['scheduled_end'] = AgendaSlotGuard::proposedEnd($start, $study->studyTypes()->pluck('study_types.id')->all());
            }
        }
        if (($doctor = $this->doctor($g)) && $doctor->id !== $study->doctor_id) {
            $changes['doctor_id'] = $doctor->id;
        }
        if ($changes !== []) {
            $study->update($changes);
        }
        $order->update(['last_control' => $control]);
        AuditLog::create([
            'user_id' => $origin->system_user_id,
            'action' => 'HL7_ORDER_UPDATED',
            'description' => "Orden {$order->placer_order_number} ({$control}) por HL7 desde «{$origin->name}».",
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'new_values' => array_map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d H:i') : $v, $changes),
        ]);

        return [$study->id, "Orden {$order->placer_order_number}: ".($changes === [] ? 'sin cambios.' : 'actualizada.')];
    }

    /** @return array{0: ?int, 1: string} */
    private function cancel(?Hl7Order $order, string $placer, Hl7Endpoint $origin, array $g): array
    {
        if ($order === null) {
            throw new Hl7Exception("No existe la orden {$placer} para cancelarla.", 'AE', '204', 'ORC-2');
        }
        $study = $order->study;
        if ($study->status === StudyStatus::CANCELADO) {
            return [$study->id, "Orden {$placer}: ya estaba cancelada."];
        }
        if ($study->status === StudyStatus::ENTREGADO) {
            throw new Hl7Exception("La orden {$placer} ya se entregó; no se cancela.", 'AE', '207', 'ORC-1');
        }
        $reason = trim($g['orc']?->get(16, 2) ?? '') ?: trim($g['orc']?->get(16, 1) ?? '') ?: 'Cancelada por el sistema solicitante (HL7).';
        $study->update([
            'status' => StudyStatus::CANCELADO,
            'cancel_reason' => mb_substr($reason, 0, 1000),
            'cancelled_at' => now(),
            'cancelled_by' => $origin->system_user_id,
        ]);
        $order->update(['last_control' => 'CA']);
        AuditLog::create([
            'user_id' => $origin->system_user_id,
            'action' => 'STUDY_CANCELLED',
            'description' => "Orden {$placer} cancelada por HL7 desde «{$origin->name}».",
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'new_values' => ['cancel_reason' => $reason],
        ]);

        return [$study->id, "Orden {$placer}: estudio #{$study->id} cancelado."];
    }

    /** OBR-4 → tipo de estudio: primero la tabla de equivalencias (del origen, luego general), después el nombre. */
    private function studyType(Segment $obr, Hl7Endpoint $origin): StudyType
    {
        $code = trim($obr->get(4, 1));
        $text = trim($obr->get(4, 2));
        if ($code !== '') {
            $map = Hl7ServiceCode::where('code', $code)
                ->where(fn ($q) => $q->where('endpoint_id', $origin->id)->orWhereNull('endpoint_id'))
                ->orderByRaw('endpoint_id IS NULL')
                ->first();
            if ($map && ($type = StudyType::find($map->study_type_id))) {
                return $type;
            }
        }
        if ($text !== '') {
            $type = StudyType::where('active', true)->whereRaw('LOWER(name) = ?', [mb_strtolower($text)])->first()
                ?? StudyType::whereRaw('LOWER(name) = ?', [mb_strtolower($text)])->first();
            if ($type) {
                return $type;
            }
        }

        throw new Hl7Exception("Servicio sin equivalencia en el catálogo: «{$code} {$text}».", 'AE', '103', 'OBR-4');
    }

    private function hasTiming(array $g): bool
    {
        return trim($g['tq1']?->get(7) ?? '') !== '' || trim($g['orc']?->get(7, 4) ?? '') !== ''
            || trim($g['obr']?->get(36) ?? '') !== '' || trim($g['obr']?->get(27, 4) ?? '') !== '' || trim($g['obr']?->get(6) ?? '') !== '';
    }

    /** Fecha y hora pedida: TQ1-7, ORC-7.4, OBR-36, OBR-27.4 u OBR-6; si no viene, ahora. */
    private function when(array $g): Carbon
    {
        foreach ([[$g['tq1'], 7, 1], [$g['orc'], 7, 4], [$g['obr'], 36, 1], [$g['obr'], 27, 4], [$g['obr'], 6, 1]] as [$seg, $f, $c]) {
            if ($seg && ($d = PatientSync::date($seg->get($f, $c)))) {
                return $d;
            }
        }

        return now()->startOfMinute();
    }

    /** Médico que pide (ORC-12 u OBR-16, XCN): por cédula o por nombre; null si no está en el catálogo. */
    private function doctor(array $g): ?Doctor
    {
        foreach ([[$g['orc'], 12], [$g['obr'], 16]] as [$seg, $f]) {
            if (! $seg) {
                continue;
            }
            $id = trim($seg->get($f, 1));
            $family = trim($seg->get($f, 2, 1, 1));
            $given = trim($seg->get($f, 3));
            if ($id !== '' && ($d = Doctor::where('professional_id', $id)->first())) {
                return $d;
            }
            if ($family !== '') {
                $full = trim("{$given} {$family}");
                $d = Doctor::whereRaw('LOWER(name) = ?', [mb_strtolower($full)])->first()
                    ?? Doctor::whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($family).'%'])
                        ->when($given !== '', fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($given).'%']))
                        ->first();
                if ($d) {
                    return $d;
                }
            }
        }

        return null;
    }

    private function notes(array $g, string $placer, Hl7Endpoint $origin): string
    {
        /** @var Segment $obr */
        $obr = $g['obr'];
        $parts = ["Orden {$placer} recibida por HL7 de «{$origin->name}»."];
        if (($reason = trim($obr->get(31, 2) ?: $obr->get(31, 1))) !== '') {
            $parts[] = "Motivo: {$reason}.";
        }
        if (($info = trim($obr->get(13))) !== '') {
            $parts[] = "Datos clínicos: {$info}.";
        }
        foreach ($g['nte'] as $n) {
            $parts[] = $n;
        }

        return mb_substr(implode(' ', $parts), 0, 2000);
    }
}

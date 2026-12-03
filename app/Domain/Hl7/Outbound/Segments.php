<?php

namespace App\Domain\Hl7\Outbound;

use App\Domain\Hl7\Ack;
use App\Domain\Hl7\Repeat;
use App\Models\Hl7Endpoint;
use App\Models\Hl7Order;
use App\Models\Hl7PatientIdentifier;
use App\Models\Hl7ServiceCode;
use App\Models\Patient;
use App\Models\Study;
use App\Models\StudyType;

/** Segmentos comunes de los mensajes de salida (MSH, PID, PV1 y el código de servicio de OBR-4). */
final class Segments
{
    /** @return array<int, mixed> */
    public static function msh(Hl7Endpoint $to, array $type, string $controlId): array
    {
        return [
            3 => (string) config('hl7.sending_application'),
            4 => (string) config('hl7.sending_facility'),
            5 => $to->remote_application,
            6 => $to->remote_facility,
            7 => now()->format('YmdHis'),
            9 => $type,
            10 => $controlId,
            11 => 'P',
            12 => $to->hl7_version ?: (string) config('hl7.version'),
        ];
    }

    public static function controlId(): string
    {
        return Ack::controlId();
    }

    /**
     * PID: nuestro número de expediente, los números que le asignaron otros sistemas y la CURP;
     * nombre como «PATERNO&&MATERNO^NOMBRE».
     *
     * @return array<int, mixed>
     */
    public static function pid(Patient $patient): array
    {
        $ids = [[(string) $patient->id, null, null, (string) config('hl7.assigning_authority'), 'MR']];
        foreach (Hl7PatientIdentifier::where('patient_id', $patient->id)->orderBy('id')->get() as $id) {
            $ids[] = [$id->value, null, null, $id->authority, $id->type ?: 'MR'];
        }
        if (! empty($patient->curp)) {
            $ids[] = [strtoupper((string) $patient->curp), null, null, 'RENAPO', 'CURP'];
        }

        return [
            1 => '1',
            3 => Repeat::of($ids),
            5 => [[(string) $patient->paternal_last_name, '', (string) $patient->maternal_last_name], (string) $patient->first_name],
            7 => $patient->birth_date?->format('Ymd'),
            8 => match (strtoupper((string) $patient->gender)) {
                'F' => 'F',
                'M' => 'M',
                default => 'O',
            },
            11 => [(string) $patient->address, null, (string) $patient->municipality, (string) $patient->state, null, 'MEX'],
            13 => $patient->phone_primary ? [(string) $patient->phone_primary, 'PRN', 'PH'] : null,
        ];
    }

    /** @return array<int, mixed> */
    public static function pv1(): array
    {
        return [1 => '1', 2 => 'O'];
    }

    /** OBR-4 / ORC: el código del otro sistema si hay equivalencia; si no, el nuestro (sistema local «L»). */
    public static function service(StudyType $type, ?Hl7Order $order, Hl7Endpoint $to): array
    {
        if ($order && $order->service_code && (int) $order->study->studyTypes()->count() === 1) {
            return [$order->service_code, $order->service_text ?: $type->name, null];
        }
        $map = Hl7ServiceCode::where('study_type_id', $type->id)
            ->where(fn ($q) => $q->where('endpoint_id', $to->id)->orWhereNull('endpoint_id'))
            ->orderByRaw('endpoint_id IS NULL')->first();
        if ($map) {
            return [$map->code, $type->name, $map->coding_system];
        }

        return ['ST'.$type->id, $type->name, 'L'];
    }

    /** Número del que atiende (ORC-3/OBR-3): el estudio; con varios servicios, estudio-servicio. */
    public static function filler(Study $study, ?StudyType $type = null, bool $multi = false): array
    {
        return [$multi && $type ? "{$study->id}-{$type->id}" : (string) $study->id, (string) config('hl7.sending_application')];
    }

    public static function placer(?Hl7Order $order): ?array
    {
        return $order ? [$order->placer_order_number, $order->endpoint?->remote_application] : null;
    }

    /** XCN «cédula^nombre». */
    public static function person(?string $cedula, ?string $name): ?array
    {
        $name = trim((string) $name);

        return $name === '' && ! $cedula ? null : [(string) $cedula, $name];
    }
}

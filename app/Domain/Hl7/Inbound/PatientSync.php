<?php

namespace App\Domain\Hl7\Inbound;

use App\Domain\Hl7\Hl7Exception;
use App\Domain\Hl7\Segment;
use App\Models\AuditLog;
use App\Models\Hl7Endpoint;
use App\Models\Hl7PatientIdentifier;
use App\Models\Patient;
use Carbon\Carbon;

/**
 * Del segmento PID a un expediente: lo encuentra por identificador (nuestro número, el número que
 * le asignó el otro sistema o la CURP), lo crea si no existe y actualiza sus datos demográficos.
 * Un identificador de un expediente unificado resuelve al expediente vigente (Patient::currentIdFor).
 */
final class PatientSync
{
    public const CURP_PATTERN = '/^[A-Z][AEIOUX][A-Z]{2}\d{6}[HMX][A-Z]{5}[A-Z0-9]\d$/';

    /**
     * Identificadores de una lista CX (PID-3 o MRG-1).
     *
     * Nuestro folio interno (autoridad propia, HL7_ASSIGNING_AUTHORITY) solo cuenta si el origen tiene permiso
     * para usarlo (`allow_internal_ids`): los folios son secuenciales y adivinables, y con él un mensaje ubica y
     * reescribe cualquier expediente (revisión de seguridad 2.0, H1). Sin permiso se ignora; si era lo único que
     * traía, el mensaje se rechaza (no se crea un expediente duplicado).
     *
     * @param  list<array<int, string>>  $cxList  repeticiones como [componente => texto]
     * @return list<array{value: string, authority: string, type: ?string, curp: bool, own: bool}>
     */
    public function identifiers(array $cxList, Hl7Endpoint $origin, ?Segment $seg = null, ?int $field = null): array
    {
        $own = strtoupper((string) config('hl7.assigning_authority'));
        $out = [];
        $ignoredOwn = false;
        foreach ($cxList as $i => $cx) {
            $value = trim($cx[1] ?? '');
            if ($value === '') {
                continue;
            }
            // CX.4 es un HD: su primer subcomponente (namespace) es la autoridad.
            $authority = trim($seg && $field ? $seg->get($field, 4, $i + 1, 1) : ($cx[4] ?? ''));
            $authority = $authority !== '' ? $authority : (string) ($origin->assigning_authority ?: $origin->name);
            $type = trim($cx[5] ?? '') ?: null;
            $isCurp = in_array(strtoupper($authority), ['CURP', 'RENAPO'], true) || strtoupper((string) $type) === 'CURP'
                || $authority === '2.16.840.1.113883.4.629';
            if (! $isCurp && strtoupper($authority) === $own && ! $origin->allow_internal_ids) {
                $ignoredOwn = true;

                continue;
            }
            $out[] = [
                'value' => $isCurp ? strtoupper($value) : $value,
                'authority' => mb_substr($authority, 0, 60),
                'type' => $type ? mb_substr($type, 0, 10) : null,
                'curp' => $isCurp,
                'own' => strtoupper($authority) === $own,
            ];
        }
        if ($out === [] && $ignoredOwn) {
            $where = $seg && $field ? $seg->name.'-'.$field : 'PID-3';
            throw new Hl7Exception("El origen «{$origin->name}» no tiene permiso para ubicar expedientes por el folio interno ({$own}); manda su propio identificador.", 'AR', '204', $where);
        }

        return $out;
    }

    /** Busca el expediente vigente; null si ninguno de los identificadores lo ubica. */
    public function find(array $identifiers): ?Patient
    {
        foreach ($identifiers as $id) {
            if ($id['own'] && ctype_digit($id['value']) && Patient::whereKey((int) $id['value'])->exists()) {
                return Patient::find(Patient::currentIdFor((int) $id['value']));
            }
        }
        foreach ($identifiers as $id) {
            if ($id['own'] || $id['curp']) {
                continue;
            }
            $patientId = Hl7PatientIdentifier::where('authority', $id['authority'])->where('value', $id['value'])->value('patient_id');
            if ($patientId) {
                return Patient::find(Patient::currentIdFor((int) $patientId));
            }
        }
        foreach ($identifiers as $id) {
            if ($id['curp'] && preg_match(self::CURP_PATTERN, $id['value'])) {
                $patient = Patient::where('curp', $id['value'])->vigentes()->orderBy('id')->first();
                if ($patient) {
                    return $patient;
                }
            }
        }

        return null;
    }

    /**
     * Encuentra o crea el expediente del PID y le aplica los datos que traiga.
     *
     * @return array{0: Patient, 1: bool} el expediente y si se creó
     */
    public function upsert(Segment $pid, Hl7Endpoint $origin, ?int $userId, string $event): array
    {
        $identifiers = $this->identifiers($pid->components(3), $origin, $pid, 3);
        if ($identifiers === []) {
            throw new Hl7Exception('PID-3 sin identificador del paciente.', 'AE', '101', 'PID-3');
        }
        $patient = $this->find($identifiers);
        $data = $this->demographics($pid);

        if ($patient === null) {
            foreach (['first_name' => 'PID-5.2', 'paternal_last_name' => 'PID-5.1', 'birth_date' => 'PID-7'] as $key => $where) {
                if (empty($data[$key])) {
                    throw new Hl7Exception("Falta {$where} para dar de alta al paciente.", 'AE', '101', substr($where, 0, 5));
                }
            }
            $patient = Patient::create(array_filter($data, fn ($v) => $v !== null && $v !== '') + [
                'state' => 'NO ESPECIFICADO',
                'municipality' => 'NO ESPECIFICADO',
                'phone_primary' => '',
                'gender' => 'Otro',
            ]);
            $this->remember($patient, $identifiers, $origin);
            AuditLog::create([
                'user_id' => $userId,
                'action' => 'HL7_PATIENT_CREATED',
                'description' => "Alta de expediente por HL7 {$event} desde «{$origin->name}».",
                'patient_id' => $patient->id,
                'model_type' => Patient::class,
                'model_id' => $patient->id,
                'new_values' => ['identifiers' => array_map(fn ($i) => $i['authority'].':'.$i['value'], $identifiers)],
            ]);

            return [$patient, true];
        }

        $this->apply($patient, $data, $origin, $userId, $event);
        $this->remember($patient, $identifiers, $origin);

        return [$patient, false];
    }

    /** Aplica los datos que llegaron (nunca borra uno que ya existe ni toca una CURP verificada). */
    public function apply(Patient $patient, array $data, Hl7Endpoint $origin, ?int $userId, string $event): void
    {
        if ($patient->curp_verified_at !== null || ! empty($patient->curp)) {
            unset($data['curp']);
        }
        $changes = [];
        foreach ($data as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $current = $patient->{$key} instanceof \DateTimeInterface ? $patient->{$key}->format('Y-m-d') : $patient->{$key};
            if ((string) $current !== (string) $value) {
                $changes[$key] = [$current, $value];
                $patient->{$key} = $value;
            }
        }
        if ($changes === []) {
            return;
        }
        $patient->save();
        AuditLog::create([
            'user_id' => $userId,
            'action' => 'HL7_PATIENT_UPDATED',
            'description' => "Datos del expediente actualizados por HL7 {$event} desde «{$origin->name}».",
            'patient_id' => $patient->id,
            'model_type' => Patient::class,
            'model_id' => $patient->id,
            'old_values' => array_map(fn ($c) => $c[0], $changes),
            'new_values' => array_map(fn ($c) => $c[1], $changes),
        ]);
    }

    /** Guarda los números que le asignan otros sistemas (el nuestro y la CURP no se guardan aquí). */
    public function remember(Patient $patient, array $identifiers, Hl7Endpoint $origin): void
    {
        foreach ($identifiers as $id) {
            if ($id['own'] || $id['curp']) {
                continue;
            }
            $existing = Hl7PatientIdentifier::where('authority', $id['authority'])->where('value', $id['value'])->first();
            if ($existing === null) {
                Hl7PatientIdentifier::create([
                    'patient_id' => $patient->id,
                    'authority' => $id['authority'],
                    'value' => $id['value'],
                    'type' => $id['type'],
                    'endpoint_id' => $origin->id,
                ]);
            } elseif (Patient::currentIdFor((int) $existing->patient_id) !== $patient->id) {
                // El otro sistema dice que ese número es de otro expediente: no se reasigna en silencio.
                throw new Hl7Exception("El identificador {$id['authority']}:{$id['value']} ya pertenece a otro expediente.", 'AE', '205', 'PID-3');
            }
        }
    }

    /** Datos del PID en columnas de patients (solo lo que vino). */
    public function demographics(Segment $pid): array
    {
        // XPN: 1 apellido (FN: .1 paterno, .3 materno opcional), 2 nombre, 3 segundos nombres.
        $paternal = trim($pid->get(5, 1, 1, 1));
        $maternal = trim($pid->get(5, 1, 1, 3));
        $given = trim($pid->get(5, 2).' '.$pid->get(5, 3));

        $birth = $this->date($pid->get(7));
        $sex = strtoupper(trim($pid->get(8)));

        $street = trim($pid->get(11, 1, 1, 1));
        $zip = trim($pid->get(11, 5));
        $city = trim($pid->get(11, 3));
        $state = trim($pid->get(11, 4));

        $phone = '';
        $email = '';
        foreach ($pid->components(13) as $i => $xtn) {
            if (strtoupper($xtn[3] ?? '') === 'INTERNET' || strtoupper($xtn[2] ?? '') === 'NET') {
                $email = $email ?: trim($xtn[4] ?? '');

                continue;
            }
            $number = trim(($xtn[6] ?? '').($xtn[7] ?? '')) ?: trim($xtn[1] ?? '');
            $phone = $phone ?: preg_replace('/[^0-9+]/', '', $number);
        }

        $curp = null;
        foreach ($pid->components(3) as $i => $cx) {
            $auth = strtoupper(trim($pid->get(3, 4, $i + 1, 1)));
            if (in_array($auth, ['CURP', 'RENAPO', '2.16.840.1.113883.4.629'], true) || strtoupper($cx[5] ?? '') === 'CURP') {
                $curp = strtoupper(trim($cx[1] ?? ''));
            }
        }

        return [
            'first_name' => $given !== '' ? mb_strtoupper($given) : null,
            'paternal_last_name' => $paternal !== '' ? mb_strtoupper($paternal) : null,
            'maternal_last_name' => $maternal !== '' ? mb_strtoupper($maternal) : null,
            'birth_date' => $birth?->format('Y-m-d'),
            'gender' => match ($sex) {
                'F' => 'F',
                'M' => 'M',
                'O', 'A', 'N' => 'Otro',
                default => null,
            },
            'address' => trim($street.($zip !== '' ? ", CP {$zip}" : '')) ?: null,
            'municipality' => $city !== '' ? mb_strtoupper($city) : null,
            'state' => $state !== '' ? mb_strtoupper($state) : null,
            'phone_primary' => $phone !== '' ? mb_substr($phone, 0, 20) : null,
            'email' => $email !== '' ? $email : null,
            'civil_status' => match (strtoupper(trim($pid->get(16)))) {
                'S' => 'Soltero(a)',
                'M' => 'Casado(a)',
                'D' => 'Divorciado(a)',
                'W' => 'Viudo(a)',
                'A' => 'Separado(a)',
                'P', 'C' => 'Unión libre',
                default => null,
            },
            'curp' => $curp && preg_match(self::CURP_PATTERN, $curp) ? $curp : null,
        ];
    }

    /** Fecha HL7 (YYYY[MM[DD[HH[MM[SS]]]]][+/-ZZZZ]) → Carbon; null si no es válida. */
    public static function date(string $value): ?Carbon
    {
        $value = trim($value);
        if (! preg_match('/^(\d{4})(\d{2})?(\d{2})?(\d{2})?(\d{2})?(\d{2})?(?:\.\d+)?([+-]\d{4})?$/', $value, $m)) {
            return null;
        }
        try {
            $tz = isset($m[7]) && $m[7] !== '' ? $m[7] : config('app.timezone');
            $date = Carbon::create((int) $m[1], (int) (($m[2] ?? '') ?: 1), (int) (($m[3] ?? '') ?: 1),
                (int) (($m[4] ?? '') ?: 0), (int) (($m[5] ?? '') ?: 0), (int) (($m[6] ?? '') ?: 0), $tz);

            return $date?->setTimezone(config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }
}

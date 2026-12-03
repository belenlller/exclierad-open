<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Id opaco y estable del paciente hacia la red (Patient.id). Nace la primera vez que un cliente lo
 * encuentra por CURP; `?patient=<ref>` solo resuelve refs que ya existen (no se adivinan ni se enumeran).
 */
class FhirPatientRef extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['patient_id', 'ref'];

    public static function forPatient(Patient $patient): string
    {
        $existing = self::where('patient_id', $patient->id)->value('ref');
        if ($existing) {
            return $existing;
        }

        $ref = 'p'.substr(hash_hmac('sha256', 'fhir-patient|'.$patient->id, (string) config('app.key')), 0, 31);
        self::firstOrCreate(['patient_id' => $patient->id], ['ref' => $ref]);

        return (string) self::where('patient_id', $patient->id)->value('ref');
    }

    public static function patientIdFor(string $ref): ?int
    {
        if (! preg_match('/^p[0-9a-f]{31}$/', $ref)) {
            return null;
        }

        $id = self::where('ref', $ref)->value('patient_id');

        return $id !== null ? (int) $id : null;
    }
}

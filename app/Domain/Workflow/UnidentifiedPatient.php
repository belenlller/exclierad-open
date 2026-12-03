<?php

namespace App\Domain\Workflow;

use App\Models\AuditLog;
use App\Models\Patient;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Paciente no identificado de urgencias (cédula 100). Se registra sin nombre ni teléfono, con edad
 * estimada, y recibe un identificador temporal visible («NO IDENTIFICADO URG-<expediente>»). Cuando se sabe
 * quién es, recepción lo concilia con la unificación de expedientes existente (PatientMerge), que conserva
 * el alias y puede revertirse.
 */
class UnidentifiedPatient
{
    public const FIRST_NAME = 'NO IDENTIFICADO';

    public static function create(int $estimatedAge, ?string $gender, ?Request $request = null): Patient
    {
        $patient = Patient::create([
            'first_name' => self::FIRST_NAME,
            // Provisional hasta tener el número de expediente (la columna no admite nulos).
            'paternal_last_name' => 'URG',
            'gender' => in_array($gender, ['M', 'F'], true) ? $gender : 'Otro',
            // Fecha de nacimiento estimada: 1 de enero del año que da la edad estimada.
            'birth_date' => Carbon::now()->subYears($estimatedAge)->startOfYear()->toDateString(),
            'municipality' => 'NO ESPECIFICADO',
            'phone_primary' => '',
            'is_unidentified' => true,
        ]);
        $patient->forceFill(['paternal_last_name' => 'URG-'.$patient->id])->save();

        AuditLog::create([
            'user_id' => $request?->user()?->id,
            'action' => 'PATIENT_CREATE',
            'patient_id' => $patient->id,
            'description' => "Paciente no identificado de urgencias: URG-{$patient->id} (edad estimada {$estimatedAge})",
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
        ]);

        return $patient;
    }
}

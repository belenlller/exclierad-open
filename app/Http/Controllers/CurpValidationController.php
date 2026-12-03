<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Services\VerificamexCurpService;
use App\Models\AuditLog;
use App\Models\CurpValidation;
use App\Models\Patient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Validación de CURP contra RENAPO (Verificamex) y aplicación de los datos oficiales
 * al paciente. Cada validación se registra en curp_validations (evidencia de cumplimiento).
 */
class CurpValidationController extends Controller
{
    /** RENAPO entrega sexo M(hombre)/F(mujer); el sistema usa gender M(masculino)/F(femenino). */
    private const SEX_TO_GENDER = ['M' => 'M', 'F' => 'F'];

    /** Campos de la validación que se pueden aplicar al expediente (`sex` se guarda como `gender`). */
    private const APPLICABLE_FIELDS = ['first_name', 'paternal_last_name', 'maternal_last_name', 'birth_date', 'sex'];

    public function validateCurp(Request $request, VerificamexCurpService $verificamex): JsonResponse
    {
        $data = $request->validate([
            'curp' => 'required|string|size:18',
            'patient_id' => 'nullable|integer|exists:patients,id',
        ]);

        $curp = strtoupper($data['curp']);

        // Evitar re-consulta si ya está verificado para este paciente con la misma CURP.
        if (! empty($data['patient_id'])) {
            $patient = Patient::find($data['patient_id']);
            if ($patient && $patient->curp === $curp && $patient->curp_verified_at) {
                return response()->json([
                    'status' => 'valid', 'cached' => true,
                    'message' => 'CURP ya verificada previamente', 'citizen' => null, 'diff' => [],
                ]);
            }
        }

        $result = $verificamex->validate($curp);

        CurpValidation::create([
            'user_id' => $request->user()?->id,
            'curp' => $curp,
            'status' => $result['status'],
            'response' => $result['raw'],
            'error_message' => $result['status'] === 'error' ? $result['message'] : null,
        ]);

        $diff = [];
        if ($result['status'] === 'valid' && ! empty($data['patient_id'])) {
            $diff = $this->computePatientDiff(Patient::find($data['patient_id']), $result['citizen']);
        }

        return response()->json([
            'status' => $result['status'], 'cached' => false,
            'message' => $result['message'], 'citizen' => $result['citizen'], 'diff' => $diff,
        ]);
    }

    /**
     * Aplica al expediente los datos oficiales de una validación RENAPO guardada en el servidor. Los valores
     * nunca se toman del navegador: salen de la validación válida más reciente de ESA CURP hecha por
     * quien aplica dentro de la vigencia (CurpValidation::latestValidFor); el navegador solo elige qué campos
     * aplicar: una lista de nombres o, por compatibilidad, un objeto del que se toman las llaves y se ignoran
     * los valores. Nunca se vacía un campo. El cambio queda en audit_log.
     */
    public function applyRenapoData(Request $request, VerificamexCurpService $verificamex): JsonResponse
    {
        $data = $request->validate([
            'patient_id' => 'required|integer|exists:patients,id',
            'curp' => 'required|string|size:18',
            'fields' => 'required|array',
        ]);

        $curp = strtoupper($data['curp']);
        $validation = CurpValidation::latestValidFor($curp, $request->user()?->id);
        $citizen = $validation ? $verificamex->citizenFromValidation($validation) : null;
        if ($citizen === null) {
            throw ValidationException::withMessages([
                'curp' => 'No hay una validación RENAPO reciente y válida de esta CURP: hay que validarla de nuevo antes de aplicar los datos.',
            ]);
        }

        $values = $this->officialValues($citizen, $this->requestedFields($data['fields']));

        DB::transaction(function () use ($data, $curp, $values, $validation, $request) {
            $patient = Patient::lockForUpdate()->findOrFail($data['patient_id']);

            $patient->fill($values);
            $patient->curp = $curp;
            $patient->curp_verified_at = now();

            $old = [];
            $new = [];
            foreach (array_keys($patient->getDirty()) as $key) {
                $old[$key] = $this->auditValue($key, $patient->getOriginal($key));
                $new[$key] = $this->auditValue($key, $patient->getAttribute($key));
            }
            $patient->save();

            AuditLog::create([
                'user_id' => $request->user()?->id,
                'action' => 'PATIENT_RENAPO_APPLIED',
                'description' => "Datos oficiales de RENAPO aplicados al expediente #{$patient->id} (validación #{$validation->id}).",
                'patient_id' => $patient->id,
                'model_type' => Patient::class,
                'model_id' => $patient->id,
                'old_values' => $old ?: null,
                'new_values' => $new + ['curp_validation_id' => $validation->id],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        }, attempts: 3);

        return response()->json(['success' => true]);
    }

    /** Nombres de campo pedidos que se pueden aplicar. Los valores que mande el navegador no se usan. */
    private function requestedFields(array $fields): array
    {
        $names = array_is_list($fields) ? $fields : array_keys($fields);

        return array_values(array_intersect(self::APPLICABLE_FIELDS, array_filter($names, 'is_string')));
    }

    /** Valores de la validación para los campos pedidos; lo que RENAPO no trae se deja como está. */
    private function officialValues(array $citizen, array $requested): array
    {
        $values = [];
        foreach ($requested as $field) {
            if ($field === 'sex') {
                // RENAPO entrega sexo (M/F) → género del sistema.
                $gender = self::SEX_TO_GENDER[(string) ($citizen['sex'] ?? '')] ?? null;
                if ($gender !== null) {
                    $values['gender'] = $gender;
                }

                continue;
            }

            $value = $field === 'birth_date'
                ? $this->isoDate($citizen['birth_date'] ?? null)
                : trim((string) ($citizen[$field] ?? ''));
            if ($value !== null && $value !== '') {
                $values[$field] = $value;
            }
        }

        return $values;
    }

    /** RENAPO puede entregar «dd/mm/aaaa»; el expediente guarda «aaaa-mm-dd». Una fecha que no se reconoce no se aplica. */
    private function isoDate(mixed $value): ?string
    {
        $v = trim((string) $value);
        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $v, $m)) {
            [$day, $month, $year] = [$m[1], $m[2], $m[3]];
        } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m)) {
            [$year, $month, $day] = [$m[1], $m[2], $m[3]];
        } else {
            return null;
        }

        return checkdate((int) $month, (int) $day, (int) $year) ? "{$year}-{$month}-{$day}" : null;
    }

    private function auditValue(string $key, mixed $value): mixed
    {
        return $value instanceof \DateTimeInterface
            ? $value->format($key === 'birth_date' ? 'Y-m-d' : 'Y-m-d H:i:s')
            : $value;
    }

    private function computePatientDiff(?Patient $patient, ?array $citizen): array
    {
        if (! $patient || ! $citizen) {
            return [];
        }

        $fields = ['first_name', 'paternal_last_name', 'maternal_last_name', 'birth_date'];
        $diff = [];

        foreach ($fields as $field) {
            $current = $patient->{$field};
            $new = $citizen[$field] ?? null;

            if ($field === 'birth_date' && $current) {
                $current = $current instanceof \DateTimeInterface ? $current->format('Y-m-d') : (string) $current;
            }

            if ($new !== null && strcasecmp((string) $current, (string) $new) !== 0) {
                $diff[$field] = ['current' => $current, 'renapo' => $new];
            }
        }

        return $diff;
    }
}

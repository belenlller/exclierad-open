<?php

namespace App\Http\Controllers\Matriz2;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\PatientCoverage;
use App\Models\Payer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Matriz 2, renglones 57 y 58: coberturas del paciente (convenio, credencial y titular del seguro). Lee quien ve
 * pacientes; escribe quien además puede editar. Altas y bajas en bitácora.
 */
class PatientCoverageController extends Controller
{
    public function index(Patient $patient): JsonResponse
    {
        return response()->json([
            'coverages' => PatientCoverage::with('payer:id,name')->where('patient_id', $patient->id)->orderBy('id')->get()
                ->map(fn (PatientCoverage $c) => $this->row($c))->values(),
            'payers' => Payer::where('active', true)->orderBy('name')->get(['id', 'name']),
            'relationships' => collect(PatientCoverage::RELATIONSHIPS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function store(Request $request, Patient $patient): JsonResponse
    {
        $data = $request->validate([
            'payer_id' => ['nullable', 'integer', 'exists:payers,id'],
            'member_number' => ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z0-9\-\/\.]+$/', 'required_without:holder_name'],
            'holder_name' => ['nullable', 'string', 'max:160', 'required_without:member_number'],
            'holder_relationship' => ['nullable', Rule::in(array_keys(PatientCoverage::RELATIONSHIPS))],
            'holder_curp' => ['nullable', 'string', 'size:18', 'regex:/^[A-Za-z0-9]{18}$/'],
            'valid_until' => ['nullable', 'date'],
        ], ['member_number.regex' => 'La credencial lleva letras, números, guion, punto o diagonal.']);
        $data['holder_curp'] = isset($data['holder_curp']) ? mb_strtoupper($data['holder_curp']) : null;
        $coverage = PatientCoverage::create($data + ['patient_id' => $patient->id]);
        $this->audit($request, $patient, 'PATIENT_COVERAGE_ADDED', 'Cobertura agregada'.($coverage->member_number ? ' (credencial '.$coverage->member_number.')' : '').'.');

        return response()->json(['coverage' => $this->row($coverage->load('payer:id,name'))], 201);
    }

    public function destroy(Request $request, Patient $patient, PatientCoverage $coverage): JsonResponse
    {
        abort_unless($coverage->patient_id === $patient->id, 404);
        $coverage->delete();
        $this->audit($request, $patient, 'PATIENT_COVERAGE_REMOVED', 'Cobertura quitada'.($coverage->member_number ? ' (credencial '.$coverage->member_number.')' : '').'.');

        return response()->json(['ok' => true]);
    }

    /** @return array<string, mixed> */
    private function row(PatientCoverage $c): array
    {
        return [
            'id' => $c->id, 'payer' => $c->payer?->name, 'payer_id' => $c->payer_id, 'member_number' => $c->member_number,
            'holder_name' => $c->holder_name, 'holder_relationship' => $c->holder_relationship,
            'holder_label' => $c->holderLabel(), 'holder_curp' => $c->holder_curp, 'valid_until' => $c->valid_until?->toDateString(),
        ];
    }

    private function audit(Request $request, Patient $patient, string $action, string $description): void
    {
        AuditLog::create([
            'user_id' => $request->user()->id, 'action' => $action, 'patient_id' => $patient->id, 'description' => $description,
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);
    }
}

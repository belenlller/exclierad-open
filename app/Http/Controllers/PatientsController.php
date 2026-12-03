<?php

namespace App\Http\Controllers;

use App\Domain\Patients\Services\DuplicateFinder;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Support\PatientSearch;
use App\Models\Study;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PatientsController extends Controller
{
    /**
     * Display a list of clinical patients.
     */
    public function index(Request $request): Response
    {
        $search = $request->input('search');

        // Los alias (expedientes unificados en otro) no salen en el listado ni en la búsqueda.
        if ($search) {
            // Búsqueda vía Scout (Meilisearch o database engine según SCOUT_DRIVER).
            // withCount añade la cantidad de estudios al hidratar; full_name y age
            // se serializan vía $appends del modelo.
            // Con el engine database se busca palabra por palabra y sin acentos (BM-01).
            $patients = Patient::searchUsesScout()
                ? Patient::search($search)
                    ->query(fn ($q) => $q->vigentes()->withCount('studies'))
                    ->paginate(15)
                    ->withQueryString()
                : Patient::vigentes()->buscar($search, PatientSearch::ALL_COLUMNS)->withCount('studies')
                    ->orderBy('paternal_last_name')
                    ->orderBy('first_name')
                    ->paginate(15)
                    ->withQueryString();
        } else {
            $patients = Patient::vigentes()->withCount('studies')
                ->orderBy('paternal_last_name')
                ->orderBy('first_name')
                ->paginate(15)
                ->withQueryString();
        }

        return Inertia::render('Patients', [
            'patients' => $patients,
            'filters' => [
                'search' => $search,
            ],
            'numberMatch' => $this->numberMatch($search),
        ]);
    }

    /**
     * Store or update a patient.
     *
     * La ruta pide `cap:menu.pacientes,crear` (alta). Con `id` es una modificación del expediente, así que además
     * pide la capacidad de editar Pacientes, la misma con la que la pantalla muestra «Editar» (Patients.vue,
     * `canEdit`). Se revisa antes de validar para no confirmar si el `id` existe.
     */
    public function store(Request $request)
    {
        if ($request->filled('id')) {
            abort_unless(\App\Support\ViewAccess::allowsCap($request->user(), 'menu.pacientes', 'editar'), 403);
        }

        $request->validate([
            'id' => 'nullable|exists:patients,id',
            'first_name' => 'required|string|max:100',
            'paternal_last_name' => 'required|string|max:100',
            'maternal_last_name' => 'nullable|string|max:100',
            'gender' => 'required|in:M,F,O',
            'curp' => 'nullable|string|size:18',
            'birth_date' => 'required|date',
            'state' => 'required|string|max:100',
            'municipality' => 'required|string|max:100',
            'address' => 'nullable|string|max:500',
            'phone_primary' => 'required|string|max:20',
            'phone_secondary' => 'nullable|string|max:20',
            'occupation' => 'nullable|string|max:150',
            'civil_status' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:150',
            'referred_by' => 'nullable|string|max:255',
            'medical_history' => 'nullable|array',
        ]);

        // Aviso de duplicado (alta nueva): con un candidato de puntaje alto, exige confirmación.
        $duplicates = $request->id ? collect() : app(DuplicateFinder::class)
            ->guardNewPatient($request->all(), $request->boolean('duplicate_confirmed'));

        // curp_verified_at NUNCA viene del cliente: se sella server-side sólo si hay una
        // validación RENAPO reciente y real (evidencia en curp_validations).
        $patient = Patient::updateOrCreate(
            ['id' => $request->id],
            $request->except('curp_verified_at')
        );
        $this->auditDuplicateOverride($request, $patient, $duplicates);

        $this->stampCurpIfVerified($request, $patient);

        return redirect()->back()->with('success', 'Paciente guardado exitosamente.');
    }

    /**
     * curp_verified_at NUNCA viene del cliente: se sella server-side sólo si hay una validación RENAPO
     * reciente y real de quien captura (evidencia en curp_validations).
     */
    private function stampCurpIfVerified(Request $request, Patient $patient): void
    {
        if (! $request->filled('curp') || $patient->curp_verified_at) {
            return;
        }
        $verified = \App\Models\CurpValidation::where('curp', strtoupper($request->curp))
            ->where('status', 'valid')
            ->where('user_id', $request->user()?->id)
            ->where('created_at', '>=', now()->subMinutes(15))
            ->exists();

        if ($verified) {
            $patient->forceFill(['curp_verified_at' => now()])->save();
        }
    }

    /**
     * Alta rápida desde la agenda (botón del modal de cita).
     * Captura mínima: nombre, apellido y teléfono; lo demás se completa cuando el
     * paciente llega (GUARDAR de recepción). Devuelve JSON para seleccionarlo
     * de inmediato en el autocomplete del modal.
     */
    public function quickStore(Request $request)
    {
        // Se llama por fetch (Accept: application/json): un error de validación responde 422 JSON con
        // los errores por campo (bootstrap/app.php) y la Agenda los muestra junto a cada campo.
        // La fecha de nacimiento es obligatoria: patients.birth_date es NOT NULL (sin ella el alta
        // terminaba en un 500).
        $validated = $request->validate([
            'first_name' => 'required|string|max:100',
            'paternal_last_name' => 'required|string|max:100',
            'maternal_last_name' => 'nullable|string|max:100',
            'phone_primary' => 'required|string|max:20',
            'birth_date' => 'required|date|before_or_equal:today',
            'gender' => 'nullable|in:M,F,O',
            // Opcional (sedes, D-16): la CURP verificada es el mejor dato para no duplicar expedientes y
            // para enlazar al paciente después (Exclie). Formato aquí; RENAPO, con «Validar».
            'curp' => ['nullable', 'string', 'size:18', 'regex:/^[A-Z][AEIOUX][A-Z]{2}\d{6}[HMX][A-Z]{5}[A-Z0-9]\d$/i'],
        ], [
            'curp.size' => 'La CURP tiene 18 caracteres.',
            'curp.regex' => 'La CURP no tiene un formato válido.',
            'required' => 'Falta :attribute.',
            'max' => ':Attribute admite hasta :max caracteres.',
            'date' => ':Attribute no es una fecha válida.',
            'birth_date.before_or_equal' => 'La fecha de nacimiento no puede ser posterior a hoy.',
            'gender.in' => 'El género no es válido.',
        ], [
            'first_name' => 'el nombre',
            'paternal_last_name' => 'el apellido paterno',
            'maternal_last_name' => 'el apellido materno',
            'phone_primary' => 'el teléfono',
            'birth_date' => 'la fecha de nacimiento',
        ]);

        // Aviso de duplicado: misma regla que el alta completa (la Agenda muestra los candidatos).
        $duplicates = app(DuplicateFinder::class)
            ->guardNewPatient($validated, $request->boolean('duplicate_confirmed'));

        $patient = Patient::create([
            ...$validated,
            'curp' => isset($validated['curp']) ? strtoupper($validated['curp']) : null,
            'gender' => $validated['gender'] ?? 'O',
            // Defaults geográficos del centro (config/brand.php); se corrigen al verificar datos en recepción.
            'state' => brand('default_state') ?: 'NO ESPECIFICADO',
            'municipality' => brand('default_municipality') ?: 'NO ESPECIFICADO',
        ]);
        $this->auditDuplicateOverride($request, $patient, $duplicates);
        $this->stampCurpIfVerified($request, $patient);

        return response()->json([
            'id' => $patient->id,
            'full_name' => $patient->full_name,
            'age' => $patient->age,
            'birth_date' => $patient->birth_date?->toDateString(),
            'phone_primary' => $patient->phone_primary,
            'studies_count' => 0,
            'label' => "{$patient->full_name} · " . ($patient->age !== null ? "{$patient->age} años · " : '')
                . "{$patient->phone_primary} · paciente nuevo",
        ], 201);
    }

    /**
     * Búsqueda por número de expediente ("123" o "#123"): si el número es de un alias, se indica el
     * expediente vigente al que se unificó.
     */
    private function numberMatch(?string $search): ?array
    {
        if (! $search || ! preg_match('/^#?\s*(\d{1,10})$/', trim($search), $m)) {
            return null;
        }
        $found = Patient::find((int) $m[1]);
        if (! $found) {
            return null;
        }
        $currentId = Patient::currentIdFor($found->id);
        $current = $currentId === $found->id ? $found : Patient::find($currentId);

        return [
            'searched_id' => $found->id,
            'via_alias' => $currentId !== $found->id,
            'patient' => ['id' => $current->id, 'full_name' => $current->full_name],
        ];
    }

    /** Alta que siguió adelante pese a un candidato de puntaje alto: queda en la bitácora. */
    private function auditDuplicateOverride(Request $request, Patient $patient, \Illuminate\Support\Collection $duplicates): void
    {
        if ($duplicates->isEmpty()) {
            return;
        }
        AuditLog::create([
            'user_id' => $request->user()?->id,
            'action' => 'PATIENT_DUPLICATE_OVERRIDE',
            'description' => "Alta confirmada pese a posibles duplicados del expediente #{$patient->id}",
            'patient_id' => $patient->id,
            'new_values' => ['candidates' => $duplicates->map(fn ($c) => ['id' => $c['patient']->id, 'score' => $c['score']])->all()],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }

    /**
     * Historial de estudios del paciente (ventana «Historial» de Pacientes). El expediente es uno solo para todas
     * las unidades (D-16): la lista sale completa, como en ExpedienteController::show, pero solo con lo que la
     * pantalla muestra. Sin pagos ni importes (el técnico y el capturista, que ven Pacientes, no ven dinero:
     * gate `cobrar`, User::seesMoneyIn) y sin la ficha completa de la unidad. La consulta queda en la bitácora,
     * y aparte si el paciente solo tiene estudios en otra unidad (CrossBranchAccess).
     */
    public function history(Request $request, $id = null)
    {
        $id = $id ?? $request->query('id');
        if (!$id) {
            return response()->json(['error' => 'ID de paciente requerido.'], 400);
        }
        $patient = Patient::findOrFail($id);
        $studies = Study::query()
            ->select(['id', 'patient_id', 'branch_id', 'study_date', 'status'])
            ->with(['branch:id,name', 'studyTypes:id,name'])
            ->where('patient_id', $patient->id)
            ->orderBy('study_date', 'desc')
            ->get();

        AuditLog::create([
            'user_id' => $request->user()?->id,
            'action' => 'PATIENT_HISTORY_VIEW',
            'patient_id' => $patient->id,
            'description' => "Consulta del historial de estudios del paciente #{$patient->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
        \App\Support\CrossBranchAccess::record($request, $request->user(), $patient->id, 'historial');

        return response()->json([
            'patient' => [
                'id' => $patient->id,
                'first_name' => $patient->first_name,
                'paternal_last_name' => $patient->paternal_last_name,
                'maternal_last_name' => $patient->maternal_last_name,
                'full_name' => $patient->full_name,
            ],
            'studies' => $studies->map(fn (Study $study) => [
                'id' => $study->id,
                'study_date' => $study->study_date?->toJSON(),
                'status' => $study->status,
                'branch' => $study->branch ? ['id' => $study->branch->id, 'name' => $study->branch->name] : null,
                'study_types' => $study->studyTypes->map(fn ($type) => ['id' => $type->id, 'name' => $type->name])->values(),
            ])->values(),
        ]);
    }
}

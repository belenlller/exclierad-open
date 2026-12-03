<?php

namespace App\Http\Controllers;

use App\Domain\Patients\Services\DuplicateFinder;
use App\Domain\Patients\Services\PatientMergeService;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\PatientMerge;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Unificación de expedientes duplicados y aviso de duplicado al registrar.
 *
 * - candidates/preview/store/revert: Gate `unificar-pacientes` en la ruta + Policy PatientMergePolicy.
 * - duplicates: lo usa el alta de pacientes (Pacientes y Agenda) antes de guardar.
 */
class PatientMergeController extends Controller
{
    public function __construct(
        private readonly DuplicateFinder $finder,
        private readonly PatientMergeService $merges,
    ) {}

    /** Candidatos con puntaje para el expediente actual (+ búsqueda puntual por número). */
    public function candidates(Request $request, Patient $patient): JsonResponse
    {
        Gate::authorize('create', PatientMerge::class);

        if ($merge = $patient->activeMergeAsSource()) {
            return response()->json([
                'message' => "Este expediente ya es alias del #{$merge->target_patient_id}.",
            ], 422);
        }

        $candidates = $this->finder->findForPatient($patient)
            ->map(fn ($c) => $this->present($c['patient']) + $this->scoreFields($c));

        // Búsqueda puntual por número de expediente (el candidato puede no salir por puntaje).
        $lookup = null;
        if ($request->filled('expediente')) {
            $lookup = $this->lookup($patient, (int) $request->input('expediente'));
        }

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'PATIENT_MERGE_CANDIDATES',
            'description' => "Consulta de posibles duplicados del expediente #{$patient->id}",
            'patient_id' => $patient->id,
            'new_values' => ['candidates' => $candidates->pluck('id')->all(), 'lookup' => $lookup['candidate']['id'] ?? null],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json([
            'patient' => $this->present($patient->loadCount('studies')),
            'candidates' => $candidates->values(),
            'lookup' => $lookup,
            'thresholds' => ['show' => DuplicateFinder::SCORE_SHOW, 'high' => DuplicateFinder::SCORE_HIGH],
        ]);
    }

    /** Resumen de lo que se movería según qué expediente se conserva. */
    public function preview(Request $request, Patient $patient, Patient $candidate): JsonResponse
    {
        Gate::authorize('create', PatientMerge::class);

        [$source, $target] = $request->input('keep') === 'candidate' ? [$patient, $candidate] : [$candidate, $patient];
        $this->merges->assertMergeable($source, $target); // 422 JSON: la ventana pide JSON

        return response()->json([
            'source' => $this->present($source),
            'target' => $this->present($target),
        ] + $this->merges->preview($source, $target));
    }

    public function store(Request $request, Patient $patient): RedirectResponse
    {
        Gate::authorize('create', PatientMerge::class);

        $data = $request->validate([
            'candidate_id' => 'required|integer|exists:patients,id',
            'keep' => 'required|in:current,candidate',
            'reason' => 'required|string|min:10|max:500',
        ], [
            'reason.required' => 'El motivo de la unificación es obligatorio.',
            'reason.min' => 'Describe el motivo con al menos 10 caracteres.',
        ]);

        $candidate = Patient::findOrFail($data['candidate_id']);
        [$source, $target] = $data['keep'] === 'candidate' ? [$patient, $candidate] : [$candidate, $patient];

        // Evidencia: con qué puntaje y razones coincidían al momento de unificar.
        $match = $this->finder->score(DuplicateFinder::attributesOf($target), $source);

        $merge = $this->merges->merge($source, $target, $request->user(), trim($data['reason']), $match);

        return redirect()->route('expediente.show', $merge->target_patient_id)->with('success',
            "Expediente #{$merge->source_patient_id} unificado: quedó como alias de este expediente. Se puede revertir desde «Unificaciones».");
    }

    public function revert(Request $request, PatientMerge $merge): RedirectResponse
    {
        Gate::authorize('revert', $merge);

        $data = $request->validate([
            'reason' => 'required|string|min:10|max:500',
        ], [
            'reason.required' => 'El motivo de la reversión es obligatorio.',
            'reason.min' => 'Describe el motivo con al menos 10 caracteres.',
        ]);

        $merge = $this->merges->revert($merge, $request->user(), trim($data['reason']));

        return redirect()->route('expediente.show', $merge->target_patient_id)->with('success',
            "Unificación revertida: el expediente #{$merge->source_patient_id} vuelve a estar vigente con lo que tenía.");
    }

    /**
     * Aviso de duplicado al registrar: misma lógica de candidatos sobre los datos capturados.
     * El alta (PatientsController::store/quickStore) vuelve a correrla en el servidor.
     */
    public function duplicates(Request $request): JsonResponse
    {
        $data = $request->validate([
            'first_name' => 'nullable|string|max:100',
            'paternal_last_name' => 'nullable|string|max:100',
            'maternal_last_name' => 'nullable|string|max:100',
            'birth_date' => 'nullable|date',
            'phone_primary' => 'nullable|string|max:20',
            'phone_secondary' => 'nullable|string|max:20',
            'curp' => 'nullable|string|max:18',
        ]);

        $candidates = $this->finder->find($data, null, 5)
            ->map(fn ($c) => $this->present($c['patient']) + $this->scoreFields($c));

        return response()->json([
            'candidates' => $candidates->values(),
            'high' => DuplicateFinder::SCORE_HIGH,
        ]);
    }

    // ── Presentación ─────────────────────────────────────────────────────────

    private function lookup(Patient $patient, int $number): array
    {
        $found = Patient::withCount('studies')->find($number);
        if (! $found) {
            return ['message' => "No existe el expediente #{$number}."];
        }

        $currentId = Patient::currentIdFor($found->id);
        $current = $currentId === $found->id ? $found : Patient::withCount('studies')->find($currentId);
        if ($current->is($patient)) {
            return ['message' => $found->is($patient)
                ? 'Es el mismo expediente.'
                : "El #{$number} ya es alias de este expediente."];
        }

        return [
            'alias_of' => $current->is($found) ? null : $number,
            'candidate' => $this->present($current) + $this->scoreFields(
                $this->finder->score(DuplicateFinder::attributesOf($patient), $current)
            ),
        ];
    }

    private function scoreFields(array $c): array
    {
        return ['score' => $c['score'], 'level' => $c['level'], 'reasons' => $c['reasons']];
    }

    private function present(Patient $p): array
    {
        $age = $p->age;

        return [
            'id' => $p->id,
            'full_name' => $p->full_name,
            'first_name' => $p->first_name,
            'paternal_last_name' => $p->paternal_last_name,
            'maternal_last_name' => $p->maternal_last_name,
            'gender' => $p->gender,
            'birth_date' => $p->birth_date?->toDateString(),
            'age' => $age,
            'phone_primary' => $p->phone_primary,
            'phone_secondary' => $p->phone_secondary,
            'email' => $p->email,
            'curp' => $p->curp,
            'studies_count' => $p->studies_count ?? $p->studies()->count(),
            'created_at' => $p->created_at?->toDateString(),
            // Misma etiqueta que el autocomplete (la usa Agenda al elegir un existente).
            'label' => "{$p->full_name} · ".($age !== null ? "{$age} años · " : '')
                .($p->birth_date ? $p->birth_date->format('d/m/Y') : 's/f')
                .' · #'.$p->id,
        ];
    }
}

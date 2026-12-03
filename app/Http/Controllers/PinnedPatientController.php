<?php

namespace App\Http\Controllers;

use App\Models\Patient;
use App\Models\UserPinnedPatient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Pacientes fijados por-usuario (M-006). Atajo omnipresente del layout raíz: cada usuario
 * clínico fija los seguimientos que le importan y los alcanza desde cualquier pantalla.
 *
 * Autorización en dos capas (no solo `auth`):
 *  - Gate `fijar-pacientes` (en las rutas): quién PUEDE usar la función (staff clínico).
 *  - UserPinnedPatientPolicy (ownership): sobre QUÉ pin — un usuario nunca gestiona el de otro.
 */
class PinnedPatientController extends Controller
{
    /** Lista ligera de los pines del usuario, con color de nivel resuelto server-side. */
    public function index(Request $request): JsonResponse
    {
        $pins = UserPinnedPatient::query()
            ->where('user_id', Auth::id())
            ->whereHas('patient', fn ($q) => $q->vigentes()) // sin alias de expedientes unificados
            ->with('patient:id,first_name,paternal_last_name,maternal_last_name')
            ->orderBy('sort_order')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'count' => $pins->count(),
            'patients' => $pins->map(fn (UserPinnedPatient $pin) => [
                'id' => $pin->id,
                'patient_id' => $pin->patient_id,
                'name' => $pin->patient?->full_name ?? '—',
                'level' => $pin->level,
                'level_label' => $pin->levelLabel(),
                'color' => $pin->levelColor(),  // clase Tailwind ya resuelta
                'reason' => $pin->reason,
            ])->values(),
        ]);
    }

    /** Fija un paciente para el usuario actual (idempotente por unique user_id+patient_id). */
    public function store(Request $request, Patient $patient): JsonResponse
    {
        $data = $request->validate([
            'level' => ['nullable', Rule::in(UserPinnedPatient::LEVELS)],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        // firstOrCreate respeta el unique: no crea duplicados si ya estaba fijado.
        $pin = UserPinnedPatient::firstOrCreate(
            ['user_id' => Auth::id(), 'patient_id' => $patient->id],
            ['level' => $data['level'] ?? 'observacion', 'reason' => $data['reason'] ?? null],
        );

        return response()->json(['ok' => true, 'id' => $pin->id], $pin->wasRecentlyCreated ? 201 : 200);
    }

    /** Cambia nivel/razón de un pin propio (ownership por Policy). */
    public function update(Request $request, UserPinnedPatient $pinnedPatient): JsonResponse
    {
        $this->authorize('update', $pinnedPatient);

        $data = $request->validate([
            'level' => ['nullable', Rule::in(UserPinnedPatient::LEVELS)],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $pinnedPatient->update($data);

        return response()->json(['ok' => true]);
    }

    /** Desfija un pin propio (ownership por Policy — cierra el IDOR sobre el pin ajeno). */
    public function destroy(UserPinnedPatient $pinnedPatient): JsonResponse
    {
        $this->authorize('delete', $pinnedPatient);

        $pinnedPatient->delete();

        return response()->json(['ok' => true]);
    }
}

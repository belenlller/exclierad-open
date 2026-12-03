<?php

namespace App\Http\Controllers\Informes;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Study;
use App\Models\StudyCollabNote;
use App\Support\Informes\StudyScope;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Colaboración entre usuarios (cédula 68): notas por estudio con autor y hora, y un canal de
 * novedades que la ventana de interpretación consulta cada pocos segundos para refrescar estados y
 * notas sin recargar la página.
 */
class CollabController extends Controller
{
    public function index(Request $request, Study $study)
    {
        abort_unless(StudyScope::allows($request->user(), $study), 404);

        return response()->json(['notes' => $this->notes($study->id, $request->user()), 'can_internal' => StudyCollabNote::seesInternal($request->user())]);
    }

    public function store(Request $request, Study $study)
    {
        abort_unless(StudyScope::allows($request->user(), $study), 404);
        $data = $request->validate(['body' => 'required|string|max:2000', 'internal' => 'sometimes|boolean']);
        // Matriz 2, renglón 22: solo un médico radiólogo escribe una nota interna.
        $internal = (bool) ($data['internal'] ?? false);
        abort_if($internal && ! StudyCollabNote::seesInternal($request->user()), 403, 'Solo los médicos radiólogos escriben notas internas.');
        $note = StudyCollabNote::create(['study_id' => $study->id, 'user_id' => $request->user()->id, 'body' => trim($data['body']), 'internal' => $internal]);
        AuditLog::create([
            'user_id' => $request->user()->id, 'action' => 'STUDY_COLLAB_NOTE',
            'patient_id' => $study->patient_id, 'study_id' => $study->id,
            'model_type' => StudyCollabNote::class, 'model_id' => $note->id,
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return response()->json(['notes' => $this->notes($study->id, $request->user())], 201);
    }

    /** Estado actual de los estudios pedidos y notas nuevas desde `since`. Solo los que el usuario ve. */
    public function feed(Request $request)
    {
        $data = $request->validate([
            'ids' => 'array|max:500',
            'ids.*' => 'integer',
            'since' => 'nullable|date',
        ]);
        $ids = $data['ids'] ?? [];
        // El navegador manda la hora en UTC; la base guarda en la zona de la app: se compara en la misma zona.
        $since = isset($data['since']) ? Carbon::parse($data['since'])->setTimezone(config('app.timezone')) : now()->subMinutes(5);
        $visible = StudyScope::apply(Study::query(), $request->user())->whereKey($ids);

        $studies = (clone $visible)->get(['id', 'status', 'updated_at'])->map(fn (Study $s) => [
            'id' => $s->id, 'status' => $s->status?->value ?? $s->status, 'label' => $s->status?->label(),
            'updated_at' => $s->updated_at?->toIso8601String(),
        ]);
        $notes = StudyCollabNote::visibleTo($request->user())->whereIn('study_id', (clone $visible)->select('studies.id'))
            ->where('created_at', '>', $since)
            ->selectRaw('study_id, COUNT(*) as n')->groupBy('study_id')->pluck('n', 'study_id');

        return response()->json(['studies' => $studies, 'new_notes' => $notes, 'server_time' => now()->toIso8601String()]);
    }

    private function notes(int $studyId, ?\App\Models\User $user): array
    {
        return StudyCollabNote::with('user:id,name')->visibleTo($user)->where('study_id', $studyId)->orderBy('id')->limit(200)->get()
            ->map(fn (StudyCollabNote $n) => ['id' => $n->id, 'body' => $n->body, 'user' => $n->user?->name, 'internal' => $n->internal,
                'user_id' => $n->user_id, 'created_at' => $n->created_at?->toIso8601String()])->all();
    }
}

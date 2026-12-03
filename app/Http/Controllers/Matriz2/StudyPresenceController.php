<?php

namespace App\Http\Controllers\Matriz2;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Study;
use App\Models\StudyPresence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Matriz 2, renglón 12: si otra persona tiene abierto el estudio, la pantalla avisa quién es, dónde y desde
 * cuándo, sin impedir el acceso. La pantalla manda un latido mientras el estudio sigue abierto; una presencia
 * sin latido en PRESENCE_SECONDS ya no cuenta. La primera apertura con alguien más dentro queda en bitácora.
 */
class StudyPresenceController extends Controller
{
    /** Segundos sin latido tras los que una presencia ya no cuenta (la pantalla late cada 30). */
    public const PRESENCE_SECONDS = 90;

    public const CONTEXTS = ['interpretacion' => 'interpretación', 'sala' => 'lista de trabajo', 'visor' => 'visor'];

    public function heartbeat(Request $request, Study $study): JsonResponse
    {
        $this->authorize('view', $study);
        $context = $this->context($request);
        $user = $request->user();
        $now = Carbon::now();

        $mine = StudyPresence::firstOrNew(['study_id' => $study->id, 'user_id' => $user->id, 'context' => $context]);
        $fresh = ! $mine->exists || $mine->last_seen_at === null || $mine->last_seen_at->lt($now->copy()->subSeconds(self::PRESENCE_SECONDS));
        $mine->opened_at = $fresh ? $now : $mine->opened_at;
        $mine->last_seen_at = $now;
        $mine->save();

        $others = $this->others($study, $user->id);
        if ($fresh && $others !== []) {
            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'STUDY_CONCURRENT_OPEN',
                'study_id' => $study->id,
                'patient_id' => $study->patient_id,
                'description' => 'Abrió el estudio mientras lo tenía abierto: '.collect($others)->pluck('name')->unique()->implode(', ').'.',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        }

        return response()->json(['others' => $others], 200, ['Cache-Control' => 'no-store']);
    }

    public function leave(Request $request, Study $study): JsonResponse
    {
        StudyPresence::where('study_id', $study->id)->where('user_id', $request->user()->id)
            ->where('context', $this->context($request))->delete();

        return response()->json(['ok' => true]);
    }

    /** @return list<array{user_id: int, name: string, role: string, context: string, since: string}> */
    private function others(Study $study, int $me): array
    {
        return StudyPresence::with('user:id,name,role')
            ->where('study_id', $study->id)->where('user_id', '!=', $me)
            ->where('last_seen_at', '>=', Carbon::now()->subSeconds(self::PRESENCE_SECONDS))
            ->orderBy('opened_at')->get()
            ->map(fn (StudyPresence $p) => [
                'user_id' => $p->user_id,
                'name' => $p->user?->name ?? 'Otra cuenta',
                'role' => $p->user?->role?->label() ?? '',
                'context' => self::CONTEXTS[$p->context] ?? $p->context,
                'since' => $p->opened_at->toIso8601String(),
            ])->values()->all();
    }

    private function context(Request $request): string
    {
        $context = (string) $request->input('context', 'interpretacion');
        abort_unless(array_key_exists($context, self::CONTEXTS), 422, 'Contexto desconocido.');

        return $context;
    }
}

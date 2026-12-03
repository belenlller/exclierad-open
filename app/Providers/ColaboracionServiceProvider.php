<?php

namespace App\Providers;

use App\Events\Colaboracion\CollabBroadcast;
use App\Http\Middleware\EnsureCollabEnabled;
use App\Models\CollabSession;
use App\Models\Study;
use App\Models\StudyCollabNote;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Colaboración en tiempo real (docs/COLABORACION.md):
 *  - POST /broadcasting/auth (autorización de canales de Reverb), solo personal con sesión y con la colaboración
 *    encendida; los canales están en routes/channels.php;
 *  - cédula 68: el cambio de estado de un estudio y sus notas de colaboración (StudyCollabNote) llegan al momento
 *    a las sesiones activas de ese estudio.
 */
class ColaboracionServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Broadcast::routes(['middleware' => ['web', 'auth', EnsureCollabEnabled::class]]);
        require base_path('routes/channels.php');

        Study::updated(function (Study $study) {
            if ($study->wasChanged('status')) {
                self::toSessionsOf($study->id, 'study', [
                    'status' => $study->status?->value ?? $study->status,
                    'status_label' => $study->status?->label(),
                ]);
            }
        });
        StudyCollabNote::created(function (StudyCollabNote $note) {
            // Una nota interna (solo radiólogos) no sale por el canal de la sesión: ahí también están el técnico y
            // quien no es médico, y el canal es uno para todos. Los radiólogos la ven en sus notas del estudio.
            if ($note->internal) {
                return;
            }
            self::toSessionsOf((int) $note->study_id, 'note', [
                'id' => $note->id, 'body' => $note->body, 'name' => $note->user?->name, 'at' => $note->created_at?->toIso8601String(),
            ]);
        });
    }

    /** Avisa a las sesiones activas del estudio. Si Reverb no responde, el cambio del estudio sigue su curso. */
    private static function toSessionsOf(int $studyId, string $name, array $data): void
    {
        if (! config('colaboracion.enabled')) {
            return;
        }
        try {
            CollabSession::query()->where('study_id', $studyId)->where('status', 'active')->get()
                ->filter(fn (CollabSession $s) => $s->isActive())
                ->each(fn (CollabSession $s) => event(CollabBroadcast::to($s, $name, $data)));
        } catch (Throwable $e) {
            Log::warning('Colaboración: no se pudo avisar el cambio del estudio', ['study_id' => $studyId, 'event' => $name, 'error' => $e->getMessage()]);
        }
    }
}

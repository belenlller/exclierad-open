<?php

declare(strict_types=1);

namespace App\Http\Controllers\Colaboracion;

use App\Domain\Clinical\Services\LocalDicomService;
use App\Domain\Colaboracion\CollabAccess;
use App\Domain\Colaboracion\CollabState;
use App\Domain\Colaboracion\VoiceNote;
use App\Domain\Pacs\Viewer\LocalUidMap;
use App\Events\Colaboracion\CollabBroadcast;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CollabMessage;
use App\Models\CollabParticipant;
use App\Models\CollabSession;
use App\Models\Study;
use App\Models\StudyCollabNote;
use App\Models\StudyImage;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Colaboración en tiempo real sobre un estudio (cédula 55 a 59, 63, 64 y 68). docs/COLABORACION.md.
 *
 * Todo pasa por aquí antes de llegar a los demás: el estado del visor, el cambio de modo, los mensajes y las notas
 * de voz. Los eventos de cliente del WebSocket están apagados (config/reverb.php), así que el modo «solo el
 * anfitrión» se hace valer en el servidor: quien no tiene turno recibe 403 y su cambio no se reparte.
 *
 * Bitácora en audit_log con nombres estables: COLLAB_SESSION_CREATED, COLLAB_INVITED, COLLAB_JOINED (al autorizar
 * el canal, routes/channels.php), COLLAB_LEFT, COLLAB_MODE_CHANGED, COLLAB_MESSAGE, COLLAB_VOICE_NOTE,
 * COLLAB_VOICE_PLAYED y COLLAB_ENDED.
 */
class CollabSessionController extends Controller
{
    /** GET /colaboracion/invitaciones: sesiones activas a las que me invitaron (y las que abrí). */
    public function invitations(Request $request): JsonResponse
    {
        if (! config('colaboracion.enabled')) {
            return response()->json(['enabled' => false, 'sessions' => []]);
        }
        $user = $request->user();
        $sessions = CollabSession::query()
            ->where('status', 'active')
            ->where('started_at', '>', now()->subHours(max(1, (int) config('colaboracion.session_hours', 12))))
            ->where(fn ($q) => $q->where('host_user_id', $user->id)
                ->orWhereHas('participants', fn ($p) => $p->where('user_id', $user->id)))
            ->with(['host:id,name', 'study.patient'])
            ->latest('id')->limit(20)->get()
            ->filter(fn (CollabSession $s) => CollabAccess::canJoin($user, $s))
            ->map(fn (CollabSession $s) => [
                'uuid' => $s->uuid,
                'host' => $s->host?->name,
                'is_host' => $s->isHost($user),
                'patient' => $s->study?->patient?->full_name,
                'study_id' => $s->study_id,
                'started_at' => $s->started_at?->toIso8601String(),
                'join_url' => route('colaboracion.join', $s),
            ])->values();

        return response()->json(['enabled' => true, 'sessions' => $sessions]);
    }

    /** GET /colaboracion/usuarios?study_id=: usuarios que pueden ver ese estudio (a quién se puede invitar). */
    public function users(Request $request): JsonResponse
    {
        $data = $request->validate(['study_id' => ['required', 'integer'], 'study_image_id' => ['nullable', 'integer'], 'study_instance_uid' => ['nullable', 'string', 'max:64']]);
        [$study, $image, $uid] = $this->target($request->user(), $data);

        return response()->json(['users' => $this->invitable($request->user(), $study, $uid, $image !== null)]);
    }

    /** POST /colaboracion: abre una sesión sobre el estudio e invita a los usuarios elegidos. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'study_id' => ['required', 'integer'],
            'study_image_id' => ['nullable', 'integer'],
            'study_instance_uid' => ['nullable', 'string', 'max:64'],
            'mode' => ['nullable', 'in:all,host'],
            'user_ids' => ['nullable', 'array', 'max:'.max(1, (int) config('colaboracion.max_participants', 20) - 1)],
            'user_ids.*' => ['integer', 'distinct'],
        ]);
        $host = $request->user();
        [$study, $image, $uid] = $this->target($host, $data);
        // Tope de sesiones activas por anfitrión y en toda la instalación: cada una guarda su foto del visor en la
        // caché (segunda revisión de seguridad 2.0, S2). Las vencidas no cuentan.
        $active = CollabSession::query()->where('status', 'active')
            ->where('started_at', '>', now()->subHours(max(1, (int) config('colaboracion.session_hours', 12))));
        abort_if((clone $active)->where('host_user_id', $host->id)->count() >= max(1, (int) config('colaboracion.max_active_sessions_per_user', 5)), 429,
            'Ya tienes abiertas todas las sesiones de colaboración que se permiten; termina una antes de abrir otra.');
        abort_if($active->count() >= max(1, (int) config('colaboracion.max_active_sessions', 100)), 429,
            'El servidor ya tiene abiertas todas las sesiones de colaboración que se permiten; intenta más tarde.');

        $session = DB::transaction(function () use ($host, $study, $image, $uid, $data) {
            $session = CollabSession::create([
                'uuid' => (string) Str::uuid(),
                'study_id' => $study->id,
                'study_image_id' => $image?->id,
                'study_instance_uid' => $uid,
                'host_user_id' => $host->id,
                'mode' => $data['mode'] ?? CollabSession::MODE_ALL,
                'status' => 'active',
                'started_at' => now(),
            ]);
            CollabParticipant::create(['collab_session_id' => $session->id, 'user_id' => $host->id, 'invited_by' => null, 'invited_at' => now()]);

            return $session;
        });
        $this->audit($request, 'COLLAB_SESSION_CREATED', 'Sesión de colaboración abierta', $session, ['mode' => $session->mode]);
        $invited = $this->invite($request, $session, $data['user_ids'] ?? []);

        return response()->json(['uuid' => $session->uuid, 'join_url' => route('colaboracion.join', $session), 'invited' => $invited], 201);
    }

    /** POST /colaboracion/{session}/invitar: el anfitrión suma invitados (uno o varios). */
    public function inviteMore(Request $request, CollabSession $session): JsonResponse
    {
        $this->assertHost($request, $session);
        $data = $request->validate(['user_ids' => ['required', 'array', 'min:1', 'max:50'], 'user_ids.*' => ['integer', 'distinct']]);
        $invited = $this->invite($request, $session, $data['user_ids']);

        return response()->json(['invited' => $invited, 'participants' => $this->participantsOf($session)]);
    }

    /** GET /colaboracion/{session}/entrar: comprueba el acceso y abre el visor con la sesión. */
    public function join(Request $request, CollabSession $session): RedirectResponse
    {
        $this->assertCanJoin($request, $session);
        // Estudio cargado como ZIP: el visor lo pide por su UID real, que el proxy traduce con esta caché
        // (igual que DicomWebController::launch).
        // Por LocalUidMap::claim, como launch: un UID que ya es de un estudio del PACS o de otro ZIP vigente no se
        // reasigna (segunda revisión de seguridad 2.0, S3; antes se escribía la caché directo y el ZIP de la sesión se
        // apropiaba del UID de otro por 24 horas).
        if ($session->study_image_id !== null) {
            abort_unless(LocalUidMap::claim($session->study_instance_uid, 'LOCAL-'.$session->study_image_id), 409,
                'Este archivo trae el mismo StudyInstanceUID que un estudio del PACS o que otro archivo DICOM.');
            try {
                app(LocalDicomService::class)->buildMetadataCache('LOCAL-'.$session->study_image_id);
            } catch (Throwable $e) {
                Log::warning('Colaboración: no se pudo preparar la metadata del estudio local', ['session' => $session->uuid, 'error' => $e->getMessage()]);
            }
        }

        return redirect('/ohif/viewer?StudyInstanceUIDs='.rawurlencode($session->study_instance_uid).'&collab='.$session->uuid);
    }

    /** GET /colaboracion/{session}: lo que necesita el visor al entrar (yo, anfitrión, modo, participantes, mensajes, foto del estado). */
    public function show(Request $request, CollabSession $session): JsonResponse
    {
        $this->assertCanJoin($request, $session);
        $user = $request->user();
        $session->loadMissing(['host:id,name', 'study.patient']);
        $study = $session->study;

        return response()->json([
            'uuid' => $session->uuid,
            'channel' => 'presence-'.$session->channelName(),
            'me' => ['id' => $user->id, 'name' => $user->name, 'is_host' => $session->isHost($user)],
            'host' => ['id' => $session->host_user_id, 'name' => $session->host?->name],
            'mode' => $session->mode,
            'study_instance_uid' => $session->study_instance_uid,
            'study' => [
                'id' => $study->id,
                'status' => $study->status?->value ?? $study->status,
                'status_label' => $study->status?->label(),
                'notes' => $this->studyNotes($study, $user),
            ],
            'participants' => $this->participantsOf($session),
            'messages' => $session->messages()->with('user:id,name')->orderByDesc('id')->limit(100)->get()->reverse()->values()
                ->map(fn (CollabMessage $m) => $this->messagePayload($session, $m)),
            'state' => CollabState::get($session),
            'limits' => [
                'state_max_bytes' => (int) config('colaboracion.state_max_bytes', 8000),
                'voice_max_bytes' => (int) config('colaboracion.voice.max_bytes'),
                'voice_max_seconds' => (int) config('colaboracion.voice.max_seconds'),
                'text_max_chars' => (int) config('colaboracion.text_max_chars', 2000),
            ],
            'ws' => $this->wsConfig($request),
        ], 200, ['Cache-Control' => 'no-store']);
    }

    /** POST /colaboracion/{session}/estado: un cambio del visor (disposición, visor o anotación) para los demás. */
    public function state(Request $request, CollabSession $session): Response
    {
        $this->assertCanJoin($request, $session);
        if (! $session->canAct($request->user())) {
            return response()->json(['message' => 'La sesión está en modo «solo el anfitrión»: tus cambios no se comparten.'], 403);
        }
        $data = $request->validate([
            'c' => ['required', 'string', 'regex:/^[a-z0-9]{4,16}$/'],
            's' => ['required', 'integer', 'min:0'],
            'k' => ['required', 'string', 'in:'.implode(',', CollabState::KINDS)],
            'p' => ['required', 'array'],
        ]);
        $json = json_encode($data['p']);
        if ($json === false || strlen($json) > (int) config('colaboracion.state_max_bytes', 8000)) {
            return response()->json(['message' => 'El cambio es demasiado grande para compartirse.'], 413);
        }
        // Además del límite por cuenta de la ruta, uno por sesión: todos los participantes juntos (S2).
        if (! \Illuminate\Support\Facades\RateLimiter::attempt('collab-state-session:'.$session->uuid, max(1, (int) config('colaboracion.state_per_session_per_minute', 2400)), fn () => true, 60)) {
            return response()->json(['message' => 'La sesión manda demasiados cambios; espera un momento.'], 429);
        }
        if (! CollabState::apply($session, $data['k'], $data['p'])) {
            return response()->json(['message' => 'La sesión ya guarda todas las anotaciones que caben; borra alguna antes de agregar otra.'], 413);
        }
        $ok = $this->broadcast($session, 'state', ['u' => $request->user()->id, 'c' => $data['c'], 's' => $data['s'], 'k' => $data['k'], 'p' => $data['p']]);

        return $ok ? response()->noContent() : response()->json(['message' => 'El servidor de tiempo real no responde.'], 503);
    }

    /** POST /colaboracion/{session}/modo: todos actúan o solo el anfitrión (cédula 59). */
    public function mode(Request $request, CollabSession $session): JsonResponse
    {
        $this->assertHost($request, $session);
        $data = $request->validate(['mode' => ['required', 'in:all,host']]);
        if ($session->mode !== $data['mode']) {
            $old = $session->mode;
            $session->update(['mode' => $data['mode']]);
            $this->audit($request, 'COLLAB_MODE_CHANGED', 'Cambio de modo de la sesión de colaboración', $session, ['from' => $old, 'to' => $data['mode']]);
            $this->broadcast($session, 'mode', ['mode' => $session->mode, 'by' => $request->user()->id], false);
        }

        return response()->json(['mode' => $session->mode]);
    }

    /** POST /colaboracion/{session}/mensajes: mensaje de texto a todos (cédula 63). */
    public function message(Request $request, CollabSession $session): JsonResponse
    {
        $this->assertCanJoin($request, $session);
        $data = $request->validate(['body' => ['required', 'string', 'max:'.(int) config('colaboracion.text_max_chars', 2000)]]);
        $body = trim($data['body']);
        abort_if($body === '', 422, 'Escribe un mensaje.');
        $msg = CollabMessage::create(['collab_session_id' => $session->id, 'user_id' => $request->user()->id, 'type' => 'text', 'body' => $body]);
        $msg->setRelation('user', $request->user());
        $this->audit($request, 'COLLAB_MESSAGE', 'Mensaje en sesión de colaboración', $session, ['message_id' => $msg->id]);
        $payload = $this->messagePayload($session, $msg);
        $this->broadcast($session, 'chat', $payload);

        return response()->json($payload, 201);
    }

    /** POST /colaboracion/{session}/voz: nota de voz grabada en el navegador, para todos (cédula 64). */
    public function voice(Request $request, CollabSession $session): JsonResponse
    {
        $this->assertCanJoin($request, $session);
        $request->validate([
            'audio' => ['required', 'file', 'max:'.(int) ceil((int) config('colaboracion.voice.max_bytes') / 1024)],
            'duration_ms' => ['required', 'integer', 'min:1'],
        ]);
        $file = $request->file('audio');
        $type = VoiceNote::check($file, (int) $request->input('duration_ms'));
        if (is_string($type)) {
            return response()->json(['message' => $type, 'errors' => ['audio' => [$type]]], 422);
        }
        // Reserva de disco y, en el demo público, tope diario de las cuentas demo (UploadQuota).
        \App\Support\UploadQuota::consume($request->user(), \App\Support\UploadQuota::ARCHIVOS, (int) $file->getSize());
        $msg = CollabMessage::create([
            'collab_session_id' => $session->id, 'user_id' => $request->user()->id, 'type' => 'voice',
            'audio_mime' => $type['mime'], 'audio_bytes' => (int) $file->getSize(), 'duration_ms' => (int) $request->input('duration_ms'),
        ]);
        $dir = trim((string) config('colaboracion.voice.dir', 'colaboracion'), '/').'/'.$session->uuid;
        $path = Storage::disk((string) config('colaboracion.voice.disk', 'local'))->putFileAs($dir, $file, $msg->id.'.'.$type['ext']);
        if (! $path) {
            $msg->delete();

            return response()->json(['message' => 'No se pudo guardar la nota de voz.'], 500);
        }
        $msg->update(['audio_path' => $path]);
        $msg->setRelation('user', $request->user());
        $this->audit($request, 'COLLAB_VOICE_NOTE', 'Nota de voz en sesión de colaboración', $session, ['message_id' => $msg->id, 'bytes' => $msg->audio_bytes, 'duration_ms' => $msg->duration_ms, 'mime' => $msg->audio_mime]);
        $payload = $this->messagePayload($session, $msg);
        $this->broadcast($session, 'voice', $payload);

        return response()->json($payload, 201);
    }

    /** GET /colaboracion/{session}/voz/{message}: el audio, solo para quien puede estar en la sesión. */
    public function voiceFile(Request $request, CollabSession $session, CollabMessage $message): Response
    {
        $this->assertCanJoin($request, $session);
        abort_unless((int) $message->collab_session_id === (int) $session->id && $message->type === 'voice' && $message->audio_path, 404);
        $disk = Storage::disk((string) config('colaboracion.voice.disk', 'local'));
        abort_unless($disk->exists($message->audio_path), 404);
        // Una reproducción por persona y nota basta en la bitácora (el navegador pide rangos varias veces).
        if (Cache::add('collab.played.'.$message->id.'.'.$request->user()->id, 1, 3600)) {
            $this->audit($request, 'COLLAB_VOICE_PLAYED', 'Nota de voz reproducida', $session, ['message_id' => $message->id]);
        }

        return response()->file($disk->path($message->audio_path), [
            'Content-Type' => $message->audio_mime ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="nota-'.$message->id.'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** POST /colaboracion/{session}/salir: el visor avisa que se cerró (bitácora de salida). */
    public function leave(Request $request, CollabSession $session): Response
    {
        $participant = $session->participantFor($request->user());
        if ($participant) {
            $participant->update(['last_left_at' => now()]);
            $this->audit($request, 'COLLAB_LEFT', 'Salida de la sesión de colaboración', $session, []);
        }

        return response()->noContent();
    }

    /** POST /colaboracion/{session}/terminar: el anfitrión cierra la sesión para todos. */
    public function end(Request $request, CollabSession $session): JsonResponse
    {
        $this->assertHost($request, $session);
        if ($session->status === 'active') {
            $session->update(['status' => 'ended', 'ended_at' => now()]);
            CollabState::forget($session);
            $this->audit($request, 'COLLAB_ENDED', 'Sesión de colaboración terminada', $session, ['messages' => $session->messages()->count()]);
            $this->broadcast($session, 'ended', ['by' => $request->user()->id], false);
        }

        return response()->json(['status' => $session->status]);
    }

    // ── Apoyo ───────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Estudio, ZIP local (si lo hay) y StudyInstanceUID que se van a compartir, ya comprobados para quien abre.
     *
     * @return array{0: Study, 1: ?StudyImage, 2: string}
     */
    private function target(User $user, array $data): array
    {
        $study = Study::query()->find($data['study_id']);
        abort_if($study === null, 404, 'Estudio no encontrado.');
        $image = null;
        if (! empty($data['study_image_id'])) {
            $image = StudyImage::query()->where('study_id', $study->id)->find($data['study_image_id']);
            abort_if($image === null || ! $image->zip_path, 404, 'El estudio no tiene ese DICOM cargado.');
            try {
                $resolved = app(LocalDicomService::class)->resolveStudy('LOCAL-'.$image->id);
            } catch (Throwable) {
                abort(404, 'No se pudo leer el DICOM del estudio.');
            }
            $uid = (string) array_key_first($resolved['index']['studies'] ?? []);
            abort_if($uid === '', 404, 'El archivo no tiene estudios DICOM.');
            // Antes de abrir la sesión: el UID del ZIP no puede ser de un estudio del PACS ni de otro ZIP vigente (S3).
            abort_unless(LocalUidMap::canClaim($uid, 'LOCAL-'.$image->id), 409,
                'Este archivo trae el mismo StudyInstanceUID que un estudio del PACS o que otro archivo DICOM.');
        } else {
            $uid = (string) ($data['study_instance_uid'] ?? $study->pacs_study_uid ?? '');
            abort_unless(preg_match('/^[0-9]+(\.[0-9]+){1,40}$/', $uid) === 1 && strlen($uid) <= 64, 422, 'El estudio no tiene imágenes en el PACS.');
            abort_unless(Study::withPacsUid($uid)->whereKey($study->id)->exists(), 422, 'Esas imágenes no son de este estudio.');
        }
        abort_unless(CollabAccess::canViewStudy($user, $study, $uid, $image !== null), 403, 'No tienes acceso a las imágenes de este estudio.');

        return [$study, $image, $uid];
    }

    /** @return list<array{id: int, name: string, role: ?string}> */
    private function invitable(User $me, Study $study, string $uid, bool $local): array
    {
        return User::query()->where(fn ($q) => $q->where('active', true)->orWhereNull('active'))->whereKeyNot($me->id)->orderBy('name')->limit(500)->get()
            ->filter(fn (User $u) => CollabAccess::canViewStudy($u, $study, $uid, $local))
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'role' => $u->role?->label()])
            ->values()->all();
    }

    /** @return list<int> ids invitados en esta llamada (los que no pueden ver el estudio se ignoran) */
    private function invite(Request $request, CollabSession $session, array $userIds): array
    {
        $max = max(2, (int) config('colaboracion.max_participants', 20));
        $study = $session->study;
        $current = $session->participants()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $added = [];
        // Mismo criterio que la lista de invitables: activo o sin la bandera (canViewStudy vuelve a comprobarlo).
        foreach (User::query()->whereIn('id', $userIds)->where(fn ($q) => $q->where('active', true)->orWhereNull('active'))->get() as $user) {
            if (in_array((int) $user->id, $current, true) || count($current) >= $max) {
                continue;
            }
            if (! CollabAccess::canViewStudy($user, $study, $session->study_instance_uid, $session->study_image_id !== null)) {
                continue;
            }
            CollabParticipant::create(['collab_session_id' => $session->id, 'user_id' => $user->id, 'invited_by' => $request->user()->id, 'invited_at' => now()]);
            $current[] = (int) $user->id;
            $added[] = (int) $user->id;
        }
        if ($added !== []) {
            $this->audit($request, 'COLLAB_INVITED', 'Invitación a sesión de colaboración', $session, ['user_ids' => $added]);
            $this->broadcast($session, 'participants', ['participants' => $this->participantsOf($session)], false);
        }

        return $added;
    }

    private function participantsOf(CollabSession $session): array
    {
        return $session->participants()->with('user:id,name')->orderBy('id')->get()->map(fn (CollabParticipant $p) => [
            'id' => $p->user_id,
            'name' => $p->user?->name,
            'is_host' => (int) $p->user_id === (int) $session->host_user_id,
            'invited_at' => $p->invited_at?->toIso8601String(),
            'first_joined_at' => $p->first_joined_at?->toIso8601String(),
            'last_joined_at' => $p->last_joined_at?->toIso8601String(),
        ])->all();
    }

    private function messagePayload(CollabSession $session, CollabMessage $m): array
    {
        return [
            'id' => $m->id,
            'type' => $m->type,
            'user_id' => $m->user_id,
            'name' => $m->user?->name,
            'body' => $m->type === 'text' ? $m->body : null,
            'duration_ms' => $m->duration_ms,
            'url' => $m->type === 'voice' ? route('colaboracion.voice-file', [$session, $m]) : null,
            'at' => $m->created_at?->toIso8601String(),
        ];
    }

    /** Notas del estudio que ESTE participante puede leer: las internas son solo de los radiólogos (visibleTo). */
    private function studyNotes(Study $study, \App\Models\User $user): array
    {
        return StudyCollabNote::with('user:id,name')->visibleTo($user)->where('study_id', $study->id)->orderByDesc('id')->limit(20)->get()->reverse()->values()
            ->map(fn (StudyCollabNote $n) => ['id' => $n->id, 'body' => $n->body, 'name' => $n->user?->name, 'at' => $n->created_at?->toIso8601String()])->all();
    }

    /** Conexión del navegador a Reverb: llave pública de la app y, si no es el mismo origen, host, puerto y esquema. */
    private function wsConfig(Request $request): array
    {
        $ws = (array) config('colaboracion.ws');
        $scheme = $ws['scheme'] ?: ($request->isSecure() ? 'wss' : 'ws');

        return [
            'key' => (string) config('broadcasting.connections.reverb.key'),
            'host' => $ws['host'] ?: $request->getHost(),
            'port' => (int) ($ws['port'] ?: $request->getPort()),
            'scheme' => in_array($scheme, ['ws', 'wss'], true) ? $scheme : 'wss',
        ];
    }

    private function assertCanJoin(Request $request, CollabSession $session): void
    {
        abort_unless(CollabAccess::canJoin($request->user(), $session), $session->isActive() ? 403 : 410,
            $session->isActive() ? 'No participas en esta sesión o ya no tienes acceso al estudio.' : 'La sesión de colaboración terminó.');
    }

    private function assertHost(Request $request, CollabSession $session): void
    {
        $this->assertCanJoin($request, $session);
        abort_unless($session->isHost($request->user()), 403, 'Solo el anfitrión puede hacer esto.');
    }

    /** Reparte por Reverb; si el servidor de tiempo real no responde, no rompe la petición (queda en el log). */
    private function broadcast(CollabSession $session, string $name, array $data, bool $toOthers = true): bool
    {
        try {
            $event = CollabBroadcast::to($session, $name, $data);
            if ($toOthers) {
                $event->dontBroadcastToCurrentUser();
            }
            event($event);

            return true;
        } catch (Throwable $e) {
            Log::warning('Colaboración: no se pudo repartir el evento', ['session' => $session->uuid, 'event' => $name, 'error' => $e->getMessage()]);

            return false;
        }
    }

    private function audit(Request $request, string $action, string $description, CollabSession $session, array $extra): void
    {
        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'description' => $description,
            'patient_id' => $session->study?->patient_id,
            'study_id' => $session->study_id,
            'model_type' => CollabSession::class,
            'model_id' => $session->id,
            'new_values' => ['session' => $session->uuid] + $extra,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}

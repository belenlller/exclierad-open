<?php

use App\Domain\Colaboracion\CollabAccess;
use App\Models\AuditLog;
use App\Models\CollabSession;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
 * Canales del WebSocket (Laravel Reverb). Los autoriza POST /broadcasting/auth, que registra
 * ColaboracionServiceProvider solo para el personal con sesión y con la colaboración encendida.
 */

// Sesión de colaboración (canal de presencia: cada quien ve quién está). Entra el anfitrión o un invitado, con la
// sesión activa y con permiso vigente de ver las imágenes del estudio (mismo criterio que el visor). Cada entrada
// queda en la bitácora: quién y cuándo (cédula 56 y NOM-024).
Broadcast::channel('collab.{uuid}', function (User $user, string $uuid) {
    $session = CollabSession::query()->where('uuid', $uuid)->first();
    if ($session === null || ! CollabAccess::canJoin($user, $session)) {
        return false;
    }
    $participant = $session->participantFor($user);
    $participant?->update([
        'first_joined_at' => $participant->first_joined_at ?? now(),
        'last_joined_at' => now(),
        'join_count' => $participant->join_count + 1,
    ]);
    AuditLog::create([
        'user_id' => $user->id,
        'action' => 'COLLAB_JOINED',
        'description' => 'Entrada a la sesión de colaboración',
        'patient_id' => $session->study?->patient_id,
        'study_id' => $session->study_id,
        'model_type' => CollabSession::class,
        'model_id' => $session->id,
        'new_values' => ['session' => $session->uuid, 'host' => $session->isHost($user)],
        'ip_address' => request()->ip(),
        'user_agent' => request()->userAgent(),
    ]);

    return ['id' => $user->id, 'name' => $user->name, 'host' => $session->isHost($user)];
});

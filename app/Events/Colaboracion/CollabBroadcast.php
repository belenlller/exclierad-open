<?php

namespace App\Events\Colaboracion;

use App\Models\CollabSession;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * Lo que el servidor reparte a los participantes de una sesión por Reverb (canal de presencia
 * `presence-collab.{uuid}`): estado del visor, modo, mensajes, notas de voz, estado del estudio y fin de sesión.
 * Se emite al momento (sin cola) y, con la cabecera X-Socket-ID, sin regresar al que lo mandó.
 */
class CollabBroadcast implements ShouldBroadcastNow
{
    use InteractsWithSockets;

    /** @param  array<string, mixed>  $data */
    public function __construct(public string $uuid, public string $name, public array $data) {}

    public function broadcastOn(): array
    {
        return [new PresenceChannel('collab.'.$this->uuid)];
    }

    public function broadcastAs(): string
    {
        return $this->name;
    }

    public function broadcastWith(): array
    {
        return $this->data;
    }

    public static function to(CollabSession $session, string $name, array $data): self
    {
        return new self($session->uuid, $name, $data);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Bitácora de mensajes HL7 (entrada y salida). Los de salida son además la cola: `pending` con
 * `next_attempt_at`; el despachador (`hl7:enviar`) los manda, guarda el ACK y reprograma si falla.
 */
class Hl7Message extends Model
{
    public const IN = 'in';

    public const OUT = 'out';

    // Entrada.
    public const PROCESSED = 'processed';

    public const ERROR = 'error';

    public const REJECTED = 'rejected';

    public const DUPLICATE = 'duplicate';

    // Salida.
    public const PENDING = 'pending';

    public const ACKED = 'acked';

    public const FAILED = 'failed';

    protected $fillable = [
        'endpoint_id', 'direction', 'message_type', 'control_id', 'status', 'ack_code', 'attempts',
        'next_attempt_at', 'last_error', 'note', 'payload', 'ack_payload', 'patient_id', 'study_id', 'peer',
        'processed_at', 'payload_hash', 'payload_bytes',
    ];

    protected function casts(): array
    {
        return [
            'next_attempt_at' => 'datetime',
            'processed_at' => 'datetime',
            'attempts' => 'integer',
            'payload_bytes' => 'integer',
        ];
    }

    /** ¿Se guardó el mensaje completo? (lo rechazado sin origen conocido y lo muy grande se guardan recortados) */
    public function payloadIsComplete(): bool
    {
        return $this->payload_bytes === null || strlen((string) $this->payload) === (int) $this->payload_bytes;
    }

    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(Hl7Endpoint::class, 'endpoint_id');
    }
}

<?php

namespace App\Console\Commands;

use App\Domain\Hl7\Inbound\InboundProcessor;
use App\Models\Hl7Message;
use Illuminate\Console\Command;

/**
 * Retención de la bitácora HL7 (revisión de seguridad 2.0, I7): los mensajes traen nombre, fecha de nacimiento,
 * domicilio y estudios del paciente. Pasados `hl7.retention_days` días se vacía su texto y el del ACK; la fila
 * queda (tipo, MSH-10, estado, fechas, expediente y estudio ligados, huella y tamaño) para la bitácora y para
 * reconocer un reenvío tardío. No borra filas. La cola de salida pendiente no se toca.
 */
class Hl7Purge extends Command
{
    protected $signature = 'hl7:depurar
        {--dias= : Días que se conserva el texto de los mensajes (por omisión HL7_BITACORA_DIAS, 90)}';

    protected $description = 'Vacía el texto de los mensajes HL7 viejos de la bitácora (conserva la fila)';

    public const MARK = '[depurado]';

    public function handle(): int
    {
        $days = max(1, (int) ($this->option('dias') ?? config('hl7.retention_days', 90)));
        $n = 0;
        Hl7Message::query()
            ->where('created_at', '<', now()->subDays($days))
            ->where('payload', '!=', self::MARK)
            ->where(fn ($q) => $q->where('direction', Hl7Message::IN)
                ->orWhereIn('status', [Hl7Message::ACKED, Hl7Message::FAILED]))
            ->chunkById(500, function ($rows) use (&$n) {
                foreach ($rows as $m) {
                    $m->forceFill([
                        // La huella y el tamaño se calculan antes de vaciar (filas anteriores a la revisión).
                        'payload_hash' => $m->payload_hash ?? ($m->direction === Hl7Message::IN && $m->payloadIsComplete()
                            ? InboundProcessor::fingerprint((string) $m->payload) : null),
                        'payload_bytes' => $m->payload_bytes ?? strlen((string) $m->payload),
                        'payload' => self::MARK,
                        'ack_payload' => null,
                    ])->saveQuietly();
                    $n++;
                }
            });

        $this->line("depurados={$n} dias={$days}");

        return self::SUCCESS;
    }
}

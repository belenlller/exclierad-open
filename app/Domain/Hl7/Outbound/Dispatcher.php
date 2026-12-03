<?php

namespace App\Domain\Hl7\Outbound;

use App\Domain\Hl7\Hl7Exception;
use App\Domain\Hl7\MllpClient;
use App\Domain\Hl7\MllpSender;
use App\Domain\Hl7\MllpTransportException;
use App\Domain\Hl7\Parser;
use App\Models\Hl7Endpoint;
use App\Models\Hl7Message;

/**
 * Manda la cola de salida por MLLP, en orden por destino. Con ACK AA/CA queda `acked`; con AE/AR
 * (el destino lo leyó y no lo aceptó) queda `failed` sin reintento; sin conexión o sin ACK se
 * reintenta con espera creciente hasta el máximo del destino. Si un mensaje de un destino falla por
 * red, los siguientes de ese destino esperan para no llegar en desorden.
 */
final class Dispatcher
{
    /** @var \Closure(Hl7Endpoint): MllpSender */
    private \Closure $clientFactory;

    public function __construct(?\Closure $clientFactory = null)
    {
        $this->clientFactory = $clientFactory ?? fn (Hl7Endpoint $e) => new MllpClient((string) $e->host, (int) $e->port, max(1, (int) $e->timeout_seconds));
    }

    /** @return array{sent: int, retry: int, failed: int} */
    public function run(int $limit = 200): array
    {
        $stats = ['sent' => 0, 'retry' => 0, 'failed' => 0];
        $blocked = [];

        $pending = Hl7Message::with('endpoint')
            ->where('direction', Hl7Message::OUT)
            ->where('status', Hl7Message::PENDING)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($pending as $msg) {
            $endpointId = (int) $msg->endpoint_id;
            if (isset($blocked[$endpointId])) {
                continue;
            }
            // Uno anterior del mismo destino espera su reintento: este también espera.
            if ($msg->next_attempt_at && $msg->next_attempt_at->isFuture()) {
                $blocked[$endpointId] = true;

                continue;
            }
            $result = $this->send($msg);
            $stats[$result]++;
            if ($result === 'retry') {
                $blocked[$endpointId] = true;
            }
        }

        return $stats;
    }

    /** Un intento. @return 'sent'|'retry'|'failed' */
    public function send(Hl7Message $msg): string
    {
        $endpoint = $msg->endpoint;
        $attempts = (int) $msg->attempts + 1;

        if ($endpoint === null || ! $endpoint->enabled || ! $endpoint->host || ! $endpoint->port) {
            return $this->retryOrFail($msg, $attempts, 'Destino apagado o sin dirección.');
        }

        try {
            $ackText = ($this->clientFactory)($endpoint)->send($msg->payload);
        } catch (MllpTransportException $e) {
            return $this->retryOrFail($msg, $attempts, $e->getMessage());
        }

        try {
            $ack = Parser::parse($ackText);
            $code = strtoupper($ack->get('MSA-1'));
            $ackFor = $ack->get('MSA-2');
        } catch (Hl7Exception $e) {
            $msg->update(['ack_payload' => $ackText]);

            return $this->retryOrFail($msg, $attempts, 'ACK ilegible: '.$e->getMessage());
        }

        if ($ackFor !== '' && $ackFor !== $msg->control_id) {
            $msg->update(['ack_payload' => $ackText]);

            return $this->retryOrFail($msg, $attempts, "El ACK responde a otro mensaje ({$ackFor}).");
        }

        if (in_array($code, ['AA', 'CA'], true)) {
            $msg->update([
                'status' => Hl7Message::ACKED,
                'ack_code' => $code,
                'ack_payload' => $ackText,
                'attempts' => $attempts,
                'last_error' => null,
                'next_attempt_at' => null,
                'processed_at' => now(),
            ]);

            return 'sent';
        }

        $text = trim($ack->get('MSA-3') ?: $ack->get('ERR-8') ?: $ack->get('ERR-3.2'));
        $msg->update([
            'status' => Hl7Message::FAILED,
            'ack_code' => mb_substr($code, 0, 2),
            'ack_payload' => $ackText,
            'attempts' => $attempts,
            'last_error' => 'El destino respondió '.$code.($text !== '' ? ": {$text}" : '.'),
            'next_attempt_at' => null,
            'processed_at' => now(),
        ]);

        return 'failed';
    }

    private function retryOrFail(Hl7Message $msg, int $attempts, string $error): string
    {
        $max = max(1, (int) ($msg->endpoint?->max_attempts ?: 10));
        if ($attempts >= $max) {
            $msg->update([
                'status' => Hl7Message::FAILED,
                'attempts' => $attempts,
                'last_error' => $error." (sin éxito tras {$attempts} intentos)",
                'next_attempt_at' => null,
            ]);

            return 'failed';
        }
        $waits = (array) config('hl7.retry_minutes', [1, 2, 5, 10, 30, 60]);
        $minutes = (int) ($waits[min($attempts - 1, count($waits) - 1)] ?? 5);
        $msg->update([
            'attempts' => $attempts,
            'last_error' => $error,
            'next_attempt_at' => now()->addMinutes($minutes),
        ]);

        return 'retry';
    }

    /** Reenvío manual desde la pantalla: vuelve a la cola como nuevo, con un MSH-10 distinto si ya se acusó. */
    public static function requeue(Hl7Message $msg): Hl7Message
    {
        if ($msg->direction !== Hl7Message::OUT) {
            throw new \InvalidArgumentException('Solo se reenvían mensajes de salida.');
        }

        return Hl7Message::create([
            'endpoint_id' => $msg->endpoint_id,
            'direction' => Hl7Message::OUT,
            'message_type' => $msg->message_type,
            'control_id' => ($newId = \App\Domain\Hl7\Ack::controlId()),
            'status' => Hl7Message::PENDING,
            'attempts' => 0,
            'next_attempt_at' => now(),
            'payload' => self::replaceControlId($msg->payload, (string) $msg->control_id, $newId),
            'patient_id' => $msg->patient_id,
            'study_id' => $msg->study_id,
            'note' => "Reenvío del mensaje #{$msg->id}.",
        ]);
    }

    /** Cambia MSH-10 por el nuevo identificador. */
    private static function replaceControlId(string $payload, string $old, string $new): string
    {
        $segments = explode("\r", $payload);
        $sep = $segments[0][3] ?? '|';
        $fields = explode($sep, $segments[0]);
        // En MSH, la posición 9 del arreglo es MSH-10 (MSH-1 es el propio separador).
        if (($fields[9] ?? null) === $old) {
            $fields[9] = $new;
        }
        $segments[0] = implode($sep, $fields);

        return implode("\r", $segments);
    }
}

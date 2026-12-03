<?php

namespace App\Domain\Hl7\Inbound;

use App\Domain\Hl7\Ack;
use App\Domain\Hl7\Hl7Exception;
use App\Domain\Hl7\Message;
use App\Domain\Hl7\Outbound\Hl7Observers;
use App\Domain\Hl7\Parser;
use App\Models\Hl7Endpoint;
use App\Models\Hl7Message;
use Illuminate\Support\Facades\DB;

/**
 * Un mensaje de entrada de principio a fin: lo analiza, identifica el origen (MSH-3/MSH-4 y su IP, que es
 * obligatoria), descarta reenvíos (mismo MSH-10 y mismo contenido del mismo origen), lo pasa al manejador dentro
 * de una transacción, lo deja en la bitácora y regresa el ACK que se responde por MLLP.
 *
 * Revisión de seguridad 2.0: un origen sin IP permitidas no recibe nada (H1); un MSH-10 repetido con otro
 * contenido se rechaza con error en vez de contestarse AA y descartarse (I6); de lo que se rechaza antes de saber
 * quién lo manda solo se guarda el MSH, el tamaño y la huella, y lo demás se guarda con tope (I7).
 */
final class InboundProcessor
{
    public function __construct(
        private readonly AdtHandler $adt,
        private readonly OrderHandler $orders,
    ) {}

    public function handle(string $raw, ?string $peerIp = null): string
    {
        try {
            $msg = Parser::parse($raw);
        } catch (Hl7Exception $e) {
            $ack = Ack::for(null, 'AR', $e->getMessage(), $e->errorCode);
            $this->log(null, null, $raw, Hl7Message::REJECTED, 'AR', $ack, $peerIp, $e->getMessage(), trusted: false);

            return $ack;
        }

        $origin = $this->origin($msg);
        if ($origin === null) {
            return $this->reject($msg, null, $raw, $peerIp, 'Origen no configurado: '.mb_substr($msg->get('MSH-3'), 0, 60).' / '.mb_substr($msg->get('MSH-4'), 0, 60).'.', trusted: false);
        }
        if (! $origin->allowsIp($peerIp)) {
            $why = $origin->ipList() === []
                ? 'El origen no tiene IP permitidas: no recibe mensajes hasta darlas de alta.'
                : 'IP '.mb_substr((string) $peerIp, 0, 64).' no autorizada para este origen.';

            return $this->reject($msg, $origin, $raw, $peerIp, $why, trusted: false);
        }
        if ($msg->controlId() === '') {
            return $this->reject($msg, $origin, $raw, $peerIp, 'Falta MSH-10 (identificador del mensaje).', '101');
        }

        // Reenvío del mismo mensaje (mismo MSH-10 y mismo contenido): se responde el ACK que ya se dio, sin
        // procesarlo otra vez. Mismo MSH-10 con otro contenido (contador reiniciado, o alguien que mandó antes los
        // MSH-10 siguientes): se rechaza con error, para que el otro sistema lo vea y no dé el cambio por hecho.
        $previous = Hl7Message::where('direction', Hl7Message::IN)->where('endpoint_id', $origin->id)
            ->where('control_id', mb_substr($msg->controlId(), 0, 64))->where('status', Hl7Message::PROCESSED)->latest('id')->first();
        if ($previous) {
            if (hash_equals((string) $this->previousFingerprint($previous), self::fingerprint($raw))) {
                // El ACK original, o uno nuevo si la bitácora ya se depuró (hl7:depurar).
                $ack = $previous->ack_payload ?: Ack::for($msg, 'AA');
                $this->log($origin, $msg, $raw, Hl7Message::DUPLICATE, 'AA', $ack, $peerIp, "Reenvío del mensaje #{$previous->id}.",
                    new InboundResult($previous->patient_id, $previous->study_id));

                return $ack;
            }

            return $this->reject($msg, $origin, $raw, $peerIp,
                "MSH-10 {$this->short($msg->controlId())} ya se usó con otro contenido (mensaje #{$previous->id}); manda el cambio con un MSH-10 nuevo.", '205');
        }

        $type = $msg->type();
        $event = $msg->get('MSH-9.2');
        try {
            $result = Hl7Observers::whileInbound(fn () => DB::transaction(function () use ($msg, $origin, $type, $event) {
                return match (true) {
                    $msg->get('MSH-9.1') === 'ADT' && AdtHandler::supports($event) => $this->adt->handle($msg, $origin),
                    in_array($type, OrderHandler::TYPES, true) => $this->orders->handle($msg, $origin),
                    $msg->get('MSH-9.1') === 'ADT' => throw new Hl7Exception("Evento ADT no soportado: {$event}.", 'AR', '201', 'MSH-9'),
                    default => throw new Hl7Exception("Tipo de mensaje no soportado: {$type}.", 'AR', '200', 'MSH-9'),
                };
            }));
        } catch (Hl7Exception $e) {
            $ack = Ack::for($msg, $e->ackCode, $e->getMessage(), $e->errorCode, $e->location);
            $this->log($origin, $msg, $raw, $e->ackCode === 'AR' ? Hl7Message::REJECTED : Hl7Message::ERROR, $e->ackCode, $ack, $peerIp, $e->getMessage());

            return $ack;
        } catch (\Throwable $e) {
            // El detalle va al log del servidor; al otro sistema solo un aviso genérico.
            report($e);
            $ack = Ack::for($msg, 'AE', 'Error interno al procesar el mensaje.', '207');
            $this->log($origin, $msg, $raw, Hl7Message::ERROR, 'AE', $ack, $peerIp, 'Error interno: '.class_basename($e));

            return $ack;
        }

        $ack = Ack::for($msg, 'AA');
        $this->log($origin, $msg, $raw, Hl7Message::PROCESSED, 'AA', $ack, $peerIp, $result->note, $result);

        return $ack;
    }

    /** Origen dado de alta por aplicación (MSH-3) e institución (MSH-4, si el origen la fija). */
    public function origin(Message $msg): ?Hl7Endpoint
    {
        $app = mb_strtolower(trim($msg->get('MSH-3.1')));
        $facility = mb_strtolower(trim($msg->get('MSH-4.1')));

        $match = Hl7Endpoint::where('direction', Hl7Endpoint::INBOUND)->where('enabled', true)->get()
            ->first(fn (Hl7Endpoint $e) => mb_strtolower(trim((string) $e->remote_application)) === $app
                && ($e->remote_facility === null || trim($e->remote_facility) === '' || mb_strtolower(trim($e->remote_facility)) === $facility));
        if ($match || ! config('hl7.accept_unknown_origins')) {
            return $match;
        }

        // Modo abierto: el origen se registra solo, apagado para salida y sin unidad (las órdenes fallan).
        return Hl7Endpoint::firstOrCreate(
            ['direction' => Hl7Endpoint::INBOUND, 'remote_application' => $msg->get('MSH-3.1'), 'remote_facility' => $msg->get('MSH-4.1') ?: null],
            ['name' => trim($msg->get('MSH-3.1').' '.$msg->get('MSH-4.1')), 'enabled' => true],
        );
    }

    /**
     * Huella del mensaje para reconocer un reenvío: todo el texto salvo MSH-7 (fecha y hora del envío, que un
     * reenvío puede cambiar), con los segmentos separados por CR y sin renglones vacíos.
     */
    public static function fingerprint(string $raw): string
    {
        $segments = array_values(array_filter(preg_split('/\r\n|\r|\n/', $raw) ?: [], fn ($seg) => trim($seg) !== ''));
        if (isset($segments[0]) && str_starts_with($segments[0], 'MSH') && strlen($segments[0]) > 3) {
            $fields = explode($segments[0][3], $segments[0]);
            if (isset($fields[6])) {
                $fields[6] = '';
            }
            $segments[0] = implode($segments[0][3], $fields);
        }

        return hash('sha256', implode("\r", $segments));
    }

    /** Huella del mensaje anterior: la guardada o, en filas viejas sin ella, la del texto si se guardó completo. */
    private function previousFingerprint(Hl7Message $previous): ?string
    {
        if ($previous->payload_hash) {
            return $previous->payload_hash;
        }
        $complete = $previous->payload_bytes === null || strlen((string) $previous->payload) === (int) $previous->payload_bytes;

        return $complete ? self::fingerprint((string) $previous->payload) : null;
    }

    private function short(string $value): string
    {
        return mb_substr($value, 0, 64);
    }

    private function reject(Message $msg, ?Hl7Endpoint $origin, string $raw, ?string $peerIp, string $why, string $code = '207', bool $trusted = true): string
    {
        $ack = Ack::for($msg, 'AR', $why, $code);
        $this->log($origin, $msg, $raw, Hl7Message::REJECTED, 'AR', $ack, $peerIp, $why, trusted: $trusted);

        return $ack;
    }

    /**
     * Lo que se guarda del mensaje (I7). Si no se sabe quién lo manda (no es HL7, origen desconocido o IP no
     * permitida) solo el primer segmento (MSH) hasta 1 KB; si viene de un origen autorizado, hasta
     * `hl7.max_logged_kb`. Tamaño y huella del mensaje completo van siempre en sus columnas.
     */
    public static function storable(string $raw, bool $trusted): string
    {
        if (! $trusted) {
            $first = (string) (preg_split('/\r\n|\r|\n/', $raw, 2)[0] ?? '');

            return mb_strcut($first, 0, 1024, 'UTF-8');
        }
        $cap = max(1, (int) config('hl7.max_logged_kb', 256)) * 1024;

        return strlen($raw) > $cap ? mb_strcut($raw, 0, $cap, 'UTF-8') : $raw;
    }

    private function log(?Hl7Endpoint $origin, ?Message $msg, string $raw, string $status, string $ackCode, string $ack, ?string $peer, ?string $note, ?InboundResult $result = null, bool $trusted = true): void
    {
        Hl7Message::create([
            'endpoint_id' => $origin?->id,
            'direction' => Hl7Message::IN,
            'message_type' => $msg ? mb_substr($msg->type(), 0, 20) : null,
            'control_id' => $msg ? mb_substr($msg->controlId(), 0, 64) : null,
            'status' => $status,
            'ack_code' => $ackCode,
            'attempts' => 1,
            'last_error' => in_array($status, [Hl7Message::PROCESSED, Hl7Message::DUPLICATE], true) || $note === null ? null : mb_substr($note, 0, 1000),
            'note' => $note !== null && $note !== '' ? mb_substr($note, 0, 500) : null,
            'payload' => self::storable($raw, $trusted),
            'payload_hash' => self::fingerprint($raw),
            'payload_bytes' => strlen($raw),
            'ack_payload' => mb_strcut($ack, 0, 65536, 'UTF-8'),
            'patient_id' => $result?->patientId,
            'study_id' => $result?->studyId,
            'peer' => $peer ? mb_substr($peer, 0, 64) : null,
            'processed_at' => now(),
        ]);
    }
}

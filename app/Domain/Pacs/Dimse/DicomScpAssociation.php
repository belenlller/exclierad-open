<?php

namespace App\Domain\Pacs\Dimse;

use Closure;
use RuntimeException;
use Throwable;

/**
 * Una asociación DICOM del lado del proveedor (SCP), sobre un flujo ya aceptado (PS3.8 capa superior).
 * Negocia Verification y la clase SOP del NormalizedHandler, en Explicit o Implicit VR Little Endian,
 * contesta C-ECHO, N-CREATE y N-SET, y cierra con A-RELEASE o A-ABORT. Una asociación a la vez por
 * proceso: el comando rad:mpps-scp abre un proceso hijo por conexión.
 */
final class DicomScpAssociation
{
    public const VERIFICATION = '1.2.840.10008.1.1';
    public const APPLICATION_CONTEXT = '1.2.840.10008.3.1.1.1';
    public const IMPLEMENTATION_CLASS_UID = '2.25.201026723082994062174952693722666111597';
    public const IMPLEMENTATION_VERSION = 'RIS_DIMSE_1';

    public const STATUS_SUCCESS = 0x0000;
    public const STATUS_PROCESSING_FAILURE = 0x0110;
    public const STATUS_UNRECOGNIZED_OPERATION = 0x0211;

    private const MAX_PDU = 16384;

    private string $callingAet = '';

    private string $calledAet = '';

    private int $peerMaxPdu = 0;

    /** @var array<int, array{abstract: string, transfer: string}> contextos aceptados */
    private array $contexts = [];

    /** Momento (microtime) en que vence la asociación completa. */
    private float $deadline = INF;

    /**
     * @param  Closure(string $callingAet): bool|null  $acceptCalling  equipos permitidos (null = cualquiera)
     * @param  int  $maxMessageBytes  tope de comando + dataset de un mensaje, sumando todos sus fragmentos
     * @param  int  $associationSeconds  plazo de la asociación completa (el de `timeout` es por lectura)
     */
    public function __construct(
        private readonly NormalizedHandler $handler,
        private readonly string $aet,
        private readonly bool $strictCalledAet = false,
        private readonly int $timeout = 30,
        private readonly ?Closure $log = null,
        private readonly ?Closure $acceptCalling = null,
        private readonly int $maxMessageBytes = 1048576,
        private readonly int $associationSeconds = 120,
    ) {}

    public function callingAet(): string
    {
        return $this->callingAet;
    }

    /** Atiende la asociación completa. No lanza: los errores de protocolo terminan en A-ABORT. */
    public function serve($stream): void
    {
        // Revisión de seguridad 2.0, I5: el plazo por lectura no basta (un byte cada 29 s mantiene viva la
        // asociación); además hay plazo total.
        $this->deadline = microtime(true) + max(1, $this->associationSeconds);
        stream_set_timeout($stream, $this->timeout);
        try {
            [$type, $body] = $this->readPdu($stream);
            if ($type !== 0x01) {
                $this->abort($stream);

                return;
            }
            if (! $this->negotiate($stream, $body)) {
                return;
            }
            $this->log("asociación aceptada de {$this->callingAet}");
            $this->messageLoop($stream);
        } catch (Throwable $e) {
            $this->log('asociación abortada: '.$e->getMessage());
            $this->abort($stream);
        }
    }

    private function negotiate($stream, string $body): bool
    {
        $this->calledAet = trim(substr($body, 4, 16));
        $this->callingAet = trim(substr($body, 20, 16));

        if ($this->strictCalledAet && strcasecmp($this->calledAet, $this->aet) !== 0) {
            // A-ASSOCIATE-RJ: permanente, usuario del servicio, AE llamado no reconocido.
            $this->write($stream, $this->pdu(0x03, "\0\x01\x01\x07"));
            $this->log("rechazada: AE llamado {$this->calledAet}");

            return false;
        }
        if ($this->acceptCalling !== null && ! ($this->acceptCalling)($this->callingAet)) {
            // A-ASSOCIATE-RJ: permanente, usuario del servicio, AE que llama no reconocido (revisión 2.0, I4).
            $this->write($stream, $this->pdu(0x03, "\0\x01\x01\x03"));
            $this->log("rechazada: el AE que llama {$this->callingAet} no es un equipo permitido desde esta IP");

            return false;
        }

        $answers = '';
        $pos = 68;
        $len = strlen($body);
        while ($pos + 4 <= $len) {
            $itemType = ord($body[$pos]);
            $itemLen = unpack('n', $body, $pos + 2)[1];
            $item = substr($body, $pos + 4, $itemLen);
            $pos += 4 + $itemLen;

            if ($itemType === 0x20) {
                $answers .= $this->presentationContext($item);
            } elseif ($itemType === 0x50) {
                $this->userInformation($item);
            }
        }

        $ac = pack('n', 1)."\0\0"
            .str_pad(substr($this->calledAet, 0, 16), 16).str_pad(substr($this->callingAet, 0, 16), 16)
            .str_repeat("\0", 32)
            .$this->item(0x10, self::APPLICATION_CONTEXT)
            .$answers
            .$this->item(0x50,
                $this->item(0x51, pack('N', self::MAX_PDU))
                .$this->item(0x52, self::IMPLEMENTATION_CLASS_UID)
                .$this->item(0x55, self::IMPLEMENTATION_VERSION));
        $this->write($stream, $this->pdu(0x02, $ac));

        return true;
    }

    /** Un contexto de presentación propuesto → su respuesta (ítem 0x21). */
    private function presentationContext(string $item): string
    {
        $id = ord($item[0]);
        $abstract = '';
        $transfers = [];
        $pos = 4;
        while ($pos + 4 <= strlen($item)) {
            $subType = ord($item[$pos]);
            $subLen = unpack('n', $item, $pos + 2)[1];
            $value = rtrim(substr($item, $pos + 4, $subLen), "\0 ");
            $pos += 4 + $subLen;
            if ($subType === 0x30) {
                $abstract = $value;
            } elseif ($subType === 0x40) {
                $transfers[] = $value;
            }
        }

        $supported = in_array($abstract, [self::VERIFICATION, $this->handler->sopClassUid()], true);
        $transfer = in_array(DicomCodec::EXPLICIT_LE, $transfers, true) ? DicomCodec::EXPLICIT_LE
            : (in_array(DicomCodec::IMPLICIT_LE, $transfers, true) ? DicomCodec::IMPLICIT_LE : null);

        // 0 = aceptado, 3 = sintaxis abstracta no soportada, 4 = sintaxis de transferencia no soportada.
        $result = ! $supported ? 3 : ($transfer === null ? 4 : 0);
        if ($result === 0) {
            $this->contexts[$id] = ['abstract' => $abstract, 'transfer' => $transfer];
        }

        return $this->item(0x21, chr($id)."\0".chr($result)."\0".$this->item(0x40, $transfer ?? DicomCodec::IMPLICIT_LE));
    }

    private function userInformation(string $item): void
    {
        $pos = 0;
        while ($pos + 4 <= strlen($item)) {
            $subType = ord($item[$pos]);
            $subLen = unpack('n', $item, $pos + 2)[1];
            if ($subType === 0x51 && $subLen === 4) {
                $this->peerMaxPdu = unpack('N', $item, $pos + 4)[1];
            }
            $pos += 4 + $subLen;
        }
    }

    private function messageLoop($stream): void
    {
        $command = '';
        $dataset = '';
        $commandDone = null;
        $pcId = 0;

        while (true) {
            [$type, $body] = $this->readPdu($stream);
            if ($type === 0x05) {
                // A-RELEASE-RQ → A-RELEASE-RP.
                $this->write($stream, $this->pdu(0x06, "\0\0\0\0"));
                $this->log('asociación liberada');

                return;
            }
            if ($type === 0x07) {
                $this->log('el otro lado abortó la asociación');

                return;
            }
            if ($type !== 0x04) {
                throw new RuntimeException("PDU inesperado ($type).");
            }

            $pos = 0;
            while ($pos + 6 <= strlen($body)) {
                $pdvLen = unpack('N', $body, $pos)[1];
                $pcId = ord($body[$pos + 4]);
                $header = ord($body[$pos + 5]);
                $fragment = substr($body, $pos + 6, $pdvLen - 2);
                $pos += 4 + $pdvLen;

                if (strlen($command) + strlen($dataset) + strlen($fragment) > $this->maxMessageBytes) {
                    // Revisión de seguridad 2.0, I5: el tope de PDU no limitaba lo acumulado entre PDU.
                    throw new RuntimeException('Mensaje DIMSE demasiado grande.');
                }
                if ($header & 0x01) {
                    $command .= $fragment;
                    if ($header & 0x02) {
                        $commandDone = DicomCodec::parseCommand($command);
                        $command = '';
                        if (DicomCodec::us($commandDone, '00000800') === DimseMessage::NO_DATASET) {
                            $this->dispatch($stream, $pcId, $commandDone, null);
                            $commandDone = null;
                        }
                    }
                } else {
                    $dataset .= $fragment;
                    if (($header & 0x02) && $commandDone !== null) {
                        $this->dispatch($stream, $pcId, $commandDone, $dataset);
                        $commandDone = null;
                        $dataset = '';
                    }
                }
            }
        }
    }

    private function dispatch($stream, int $pcId, array $command, ?string $rawDataset): void
    {
        $context = $this->contexts[$pcId] ?? throw new RuntimeException("Contexto de presentación $pcId no aceptado.");
        $dataset = $rawDataset === null ? null
            : DicomCodec::parse($rawDataset, $context['transfer'] === DicomCodec::EXPLICIT_LE);
        $message = new DimseMessage($pcId, $context['abstract'], $context['transfer'], $command, $dataset);

        $field = $message->commandField();
        $sopClass = $message->affectedSopClass() ?? $message->requestedSopClass() ?? $context['abstract'];
        $sopInstance = null;
        $status = self::STATUS_UNRECOGNIZED_OPERATION;

        try {
            if ($field === DimseMessage::C_ECHO_RQ) {
                $status = self::STATUS_SUCCESS;
            } elseif ($field === DimseMessage::N_CREATE_RQ && $sopClass === $this->handler->sopClassUid()) {
                // Si la modalidad no trae el UID de la instancia, lo asigna el SCP (PS3.7 10.1.5).
                $sopInstance = $message->affectedSopInstance() ?? \App\Domain\Pacs\Worklist\DicomUid::generate();
                $status = $this->handler->nCreate($sopInstance, $dataset ?? [], $this->callingAet);
            } elseif ($field === DimseMessage::N_SET_RQ && $sopClass === $this->handler->sopClassUid()) {
                $sopInstance = $message->requestedSopInstance() ?? '';
                $status = $this->handler->nSet($sopInstance, $dataset ?? [], $this->callingAet);
            }
        } catch (Throwable $e) {
            report($e);
            $status = self::STATUS_PROCESSING_FAILURE;
        }

        $response = [
            0x0002 => $sopClass,
            0x0100 => $field | 0x8000,
            0x0120 => $message->messageId(),
            0x0800 => DimseMessage::NO_DATASET,
            0x0900 => $status,
        ];
        if ($sopInstance !== null && $sopInstance !== '') {
            $response[0x1000] = $sopInstance;
        }
        $this->log(sprintf('comando 0x%04X → estado 0x%04X', $field, $status));
        $this->sendCommand($stream, $pcId, DicomCodec::encodeCommand($response));
    }

    private function sendCommand($stream, int $pcId, string $command): void
    {
        // Fragmentos que quepan en el PDU máximo del otro lado (6 bytes de encabezado de PDV).
        $max = $this->peerMaxPdu > 0 ? max(64, $this->peerMaxPdu - 6) : strlen($command);
        $chunks = str_split($command, max(1, $max));
        foreach ($chunks as $i => $chunk) {
            $header = 0x01 | ($i === count($chunks) - 1 ? 0x02 : 0x00);
            $pdv = pack('N', strlen($chunk) + 2).chr($pcId).chr($header).$chunk;
            $this->write($stream, $this->pdu(0x04, $pdv));
        }
    }

    private function abort($stream): void
    {
        @fwrite($stream, $this->pdu(0x07, "\0\0\0\0"));
    }

    /** @return array{0: int, 1: string} */
    private function readPdu($stream): array
    {
        $header = $this->readExactly($stream, 6);
        $type = ord($header[0]);
        $len = unpack('N', $header, 2)[1];
        if ($len > min(4 * 1024 * 1024, max(self::MAX_PDU, $this->maxMessageBytes) + 1024)) {
            throw new RuntimeException('PDU demasiado grande.');
        }

        return [$type, $len > 0 ? $this->readExactly($stream, $len) : ''];
    }

    private function readExactly($stream, int $n): string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            $left = $this->deadline - microtime(true);
            if ($left <= 0) {
                throw new RuntimeException('Plazo de la asociación agotado.');
            }
            // Cada lectura espera lo menor entre su plazo y lo que le queda a la asociación.
            stream_set_timeout($stream, max(1, (int) min($this->timeout, ceil($left))));
            $chunk = fread($stream, $n - strlen($buf));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($stream);
                throw new RuntimeException($meta['timed_out'] ? 'Tiempo de espera agotado.' : 'Conexión cerrada.');
            }
            $buf .= $chunk;
        }

        return $buf;
    }

    private function write($stream, string $bytes): void
    {
        $written = 0;
        while ($written < strlen($bytes)) {
            $n = fwrite($stream, substr($bytes, $written));
            if ($n === false || $n === 0) {
                throw new RuntimeException('No se pudo escribir en la conexión.');
            }
            $written += $n;
        }
    }

    private function pdu(int $type, string $body): string
    {
        return chr($type)."\0".pack('N', strlen($body)).$body;
    }

    private function item(int $type, string $value): string
    {
        return chr($type)."\0".pack('n', strlen($value)).$value;
    }

    private function log(string $line): void
    {
        if ($this->log) {
            ($this->log)($line);
        }
    }
}

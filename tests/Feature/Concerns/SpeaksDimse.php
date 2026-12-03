<?php

namespace Tests\Feature\Concerns;

use App\Domain\Pacs\Dimse\DicomCodec;
use App\Domain\Pacs\Dimse\DicomScpAssociation;
use App\Domain\Pacs\Mpps\MppsProcessor;

/**
 * Lado de la modalidad (SCU) armado byte a byte según PS3.8, para hablar con DicomScpAssociation por un
 * par de sockets dentro del mismo proceso (misma base de pruebas). La prueba contra DCMTK real va aparte
 * (tools/dicom/README.md).
 */
trait SpeaksDimse
{
    /** PC 1 = MPPS, PC 3 = Verification, ambos en Implicit VR Little Endian. */
    protected function associateRq(string $called = 'RIS_MPPS', string $calling = 'MODALIDAD1'): string
    {
        $pc = fn (int $id, string $abstract) => $this->dicomItem(0x20, chr($id)."\0\0\0"
            .$this->dicomItem(0x30, $abstract).$this->dicomItem(0x40, DicomCodec::IMPLICIT_LE));
        $body = pack('n', 1)."\0\0".str_pad($called, 16).str_pad($calling, 16).str_repeat("\0", 32)
            .$this->dicomItem(0x10, DicomScpAssociation::APPLICATION_CONTEXT)
            .$pc(1, MppsProcessor::SOP_CLASS)
            .$pc(3, DicomScpAssociation::VERIFICATION)
            .$this->dicomItem(0x50, $this->dicomItem(0x51, pack('N', 16384)));

        return $this->dicomPdu(0x01, $body);
    }

    protected function releaseRq(): string
    {
        return $this->dicomPdu(0x05, "\0\0\0\0");
    }

    /** P-DATA con el comando y, si hay, el conjunto de datos en otro PDU (como lo hace DCMTK). */
    protected function dimse(int $pcId, array $command, ?array $dataset = null): string
    {
        $command[0x0800] = $dataset === null ? 0x0101 : 0x0000;
        $cmd = DicomCodec::encodeCommand($command);
        $out = $this->dicomPdu(0x04, pack('N', strlen($cmd) + 2).chr($pcId)."\x03".$cmd);
        if ($dataset !== null) {
            $ds = DicomCodec::encodeImplicit($dataset);
            $out .= $this->dicomPdu(0x04, pack('N', strlen($ds) + 2).chr($pcId)."\x02".$ds);
        }

        return $out;
    }

    protected function nCreate(string $sopInstanceUid, array $dataset, int $messageId = 1): string
    {
        return $this->dimse(1, [0x0002 => MppsProcessor::SOP_CLASS, 0x0100 => 0x0140, 0x0110 => $messageId, 0x1000 => $sopInstanceUid], $dataset);
    }

    protected function nSet(string $sopInstanceUid, array $dataset, int $messageId = 2): string
    {
        return $this->dimse(1, [0x0003 => MppsProcessor::SOP_CLASS, 0x0100 => 0x0120, 0x0110 => $messageId, 0x1001 => $sopInstanceUid], $dataset);
    }

    protected function cEcho(int $messageId = 9): string
    {
        return $this->dimse(3, [0x0002 => DicomScpAssociation::VERIFICATION, 0x0100 => 0x0030, 0x0110 => $messageId]);
    }

    /**
     * Manda todo lo que diría la modalidad, deja que el SCP lo atienda y regresa lo que contestó:
     * tipos de PDU y los comandos de respuesta decodificados.
     *
     * @return array{pdus: list<int>, responses: list<array>, accepted: array<int,int>}
     */
    protected function converse(string $bytes): array
    {
        [$modality, $scp] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fwrite($modality, $bytes);
        $association = new DicomScpAssociation(app(MppsProcessor::class), 'RIS_MPPS', false, 2);
        $association->serve($scp);
        fclose($scp);

        $raw = stream_get_contents($modality);
        fclose($modality);

        return $this->parseScpReply((string) $raw);
    }

    /**
     * Lo que contestó el SCP: tipos de PDU, comandos de respuesta decodificados y contextos aceptados.
     *
     * @return array{pdus: list<int>, responses: list<array>, accepted: array<int,int>}
     */
    protected function parseScpReply(string $raw): array
    {
        $pdus = [];
        $responses = [];
        $accepted = [];
        $pos = 0;
        while ($pos + 6 <= strlen($raw)) {
            $type = ord($raw[$pos]);
            $len = unpack('N', $raw, $pos + 2)[1];
            $body = substr($raw, $pos + 6, $len);
            $pos += 6 + $len;
            $pdus[] = $type;
            if ($type === 0x02) {
                $p = 68;
                while ($p + 4 <= strlen($body)) {
                    $itemLen = unpack('n', $body, $p + 2)[1];
                    if (ord($body[$p]) === 0x21) {
                        $accepted[ord($body[$p + 4])] = ord($body[$p + 6]);
                    }
                    $p += 4 + $itemLen;
                }
            } elseif ($type === 0x04) {
                $responses[] = DicomCodec::parseCommand(substr($body, 6));
            }
        }

        return ['pdus' => $pdus, 'responses' => $responses, 'accepted' => $accepted];
    }

    private function dicomPdu(int $type, string $body): string
    {
        return chr($type)."\0".pack('N', strlen($body)).$body;
    }

    private function dicomItem(int $type, string $value): string
    {
        return chr($type)."\0".pack('n', strlen($value)).$value;
    }
}

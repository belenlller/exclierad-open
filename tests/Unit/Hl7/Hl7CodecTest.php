<?php

namespace Tests\Unit\Hl7;

use App\Domain\Hl7\Encoding;
use App\Domain\Hl7\Hl7Exception;
use App\Domain\Hl7\MessageBuilder;
use App\Domain\Hl7\Mllp;
use App\Domain\Hl7\MllpClient;
use App\Domain\Hl7\MllpServer;
use App\Domain\Hl7\MllpTransportException;
use App\Domain\Hl7\Parser;
use App\Domain\Hl7\Repeat;
use PHPUnit\Framework\TestCase;

/**
 * Motor HL7 v2.x: análisis (delimitadores del MSH, repeticiones, componentes, escapes), generación
 * con escape y vuelta completa, marco MLLP y el ida y vuelta por un socket TCP real. Datos ficticios.
 */
class Hl7CodecTest extends TestCase
{
    private const ADT = "MSH|^~\\&|HIS|HOSP|RIS|IMG|20261119103000||ADT^A04^ADT_A01|MSG0001|P|2.5.1\r"
        ."EVN|A04|20261119103000\r"
        ."PID|1||EXP-1001^^^HIS^MR~FIMD930620MCHRNN03^^^RENAPO^CURP||PRUEBA&&FICTICIA^ANA^MARIA||19930620|F|||CALLE 1 \\T\\ 2^^CIUDAD DEMO^ESTADO DEMO^01000^MEX||^PRN^PH^^^55^12345678\r";

    public function test_parses_fields_components_repetitions_and_subcomponents(): void
    {
        $m = Parser::parse(self::ADT);

        $this->assertSame('ADT^A04', $m->type());
        $this->assertSame('MSG0001', $m->controlId());
        $this->assertSame('2.5.1', $m->version());
        $this->assertSame('|', $m->get('MSH-1'));
        $this->assertSame('^~\\&', $m->get('MSH-2'));
        $this->assertSame('HIS', $m->get('MSH-3'));
        $this->assertSame('EXP-1001', $m->get('PID-3.1'));
        $this->assertSame('HIS', $m->get('PID-3.4'));
        $this->assertSame('FIMD930620MCHRNN03', $m->get('PID-3[2].1'));
        $this->assertSame('CURP', $m->get('PID-3[2].5'));
        $this->assertSame('PRUEBA', $m->get('PID-5.1'));
        $this->assertSame('FICTICIA', $m->get('PID-5.1.3'));
        $this->assertSame('ANA', $m->get('PID-5.2'));
        $this->assertSame('CALLE 1 & 2', $m->get('PID-11.1'), 'El escape \\T\\ vuelve a ser «&».');
        $this->assertCount(2, $m->segment('PID')->repetitions(3));
        $this->assertSame('', $m->get('PID-30'));
    }

    public function test_accepts_lf_and_crlf_segment_separators(): void
    {
        $m = Parser::parse(str_replace("\r", "\r\n", self::ADT));
        $this->assertCount(3, $m->all());
        $m = Parser::parse(str_replace("\r", "\n", self::ADT));
        $this->assertSame('ANA', $m->get('PID-5.2'));
    }

    public function test_custom_delimiters_come_from_msh(): void
    {
        $m = Parser::parse("MSH#!*%@#HIS#H#R#I#20261119##ADT!A08#X1#P#2.3\rPID#1##99!!!HIS");
        $this->assertSame('ADT^A08', $m->type());
        $this->assertSame('99', $m->get('PID-3.1'));
        $this->assertSame('HIS', $m->get('PID-3.4'));
    }

    public function test_rejects_messages_without_msh(): void
    {
        $this->expectException(Hl7Exception::class);
        Parser::parse("PID|1||X\r");
    }

    public function test_escape_and_unescape_round_trip(): void
    {
        $e = Encoding::default();
        $text = "a|b^c&d~e\\f\nrenglón 2";
        $escaped = $e->escape($text);
        $this->assertSame('a\\F\\b\\S\\c\\T\\d\\R\\e\\E\\f\\.br\\renglón 2', $escaped);
        $this->assertSame($text, $e->unescape($escaped));
        $this->assertSame('A', $e->unescape('\\X41\\'));
    }

    public function test_builder_escapes_and_parses_back(): void
    {
        $b = (new MessageBuilder)
            ->segment('MSH', [3 => 'RIS', 4 => 'IMG', 9 => ['ORU', 'R01', 'ORU_R01'], 10 => 'C1', 11 => 'P', 12 => '2.5.1'])
            ->segment('PID', [1 => '1', 3 => new Repeat(['7', null, null, 'RIS', 'MR'], ['X-9', null, null, 'HIS', 'MR']), 5 => [['PRUEBA', '', 'FICTICIA'], 'ANA']])
            ->segment('OBX', [1 => '1', 2 => 'TX', 3 => ['18782-3', 'Hallazgos', 'LN'], 5 => 'Hígado 10|12 cm ^ sin lesiones & normal']);
        $raw = $b->build();

        $this->assertStringStartsWith("MSH|^~\\&|RIS|IMG|||||ORU^R01^ORU_R01|C1|P|2.5.1\r", $raw);
        $this->assertStringContainsString('PID|1||7^^^RIS^MR~X-9^^^HIS^MR||PRUEBA&&FICTICIA^ANA', $raw);
        $m = Parser::parse($raw);
        $this->assertSame('Hígado 10|12 cm ^ sin lesiones & normal', $m->get('OBX-5'));
        $this->assertSame('X-9', $m->get('PID-3[2].1'));
        $this->assertSame($raw, $m->toString(), 'Analizar y volver a texto deja el mensaje idéntico.');
    }

    public function test_mllp_extracts_complete_frames_and_keeps_partial(): void
    {
        $buf = 'basura'.Mllp::frame('UNO').Mllp::frame('DOS')."\x0BTRE";
        $this->assertSame(['UNO', 'DOS'], Mllp::extract($buf));
        $this->assertSame("\x0BTRE", $buf);
        $buf .= "S\x1C\x0D";
        $this->assertSame(['TRES'], Mllp::extract($buf));
        $this->assertSame('', $buf);
    }

    /** Ida y vuelta por TCP real: el servidor corre en un proceso hijo y el cliente manda y lee el ACK. */
    public function test_mllp_round_trip_over_tcp_socket(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Sin pcntl.');
        }
        $server = new MllpServer('127.0.0.1', 0, fn (string $msg, ?string $ip) => 'ACK:'.strlen($msg).':'.$ip, null);
        $port = $server->listen();

        $pid = pcntl_fork();
        if ($pid === 0) {
            $server->run(3.0);
            exit(0);
        }

        try {
            $client = new MllpClient('127.0.0.1', $port, 3);
            $this->assertSame('ACK:'.strlen(self::ADT).':127.0.0.1', $client->send(self::ADT));
            // Segunda conexión: el servidor sigue atendiendo.
            $this->assertSame('ACK:3:127.0.0.1', $client->send('abc'));
        } finally {
            pcntl_waitpid($pid, $status);
        }
    }

    public function test_client_reports_transport_error_when_nobody_listens(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($probe, false);
        fclose($probe);
        $port = (int) substr($name, strrpos($name, ':') + 1);

        $this->expectException(MllpTransportException::class);
        (new MllpClient('127.0.0.1', $port, 1))->send('MSH|^~\\&|X');
    }
}

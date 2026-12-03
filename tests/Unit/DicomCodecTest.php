<?php

namespace Tests\Unit;

use App\Domain\Pacs\Dimse\DicomCodec;
use PHPUnit\Framework\TestCase;

/** Codificación DICOM mínima del receptor MPPS: Implicit y Explicit VR Little Endian, con secuencias. */
class DicomCodecTest extends TestCase
{
    public function test_comando_ida_y_vuelta(): void
    {
        $bytes = DicomCodec::encodeCommand([0x0100 => 0x8140, 0x0120 => 7, 0x0900 => 0, 0x1000 => '1.2.3']);
        $cmd = DicomCodec::parseCommand($bytes);

        $this->assertSame(0x8140, DicomCodec::us($cmd, '00000100'));
        $this->assertSame(7, DicomCodec::us($cmd, '00000120'));
        $this->assertSame('1.2.3', DicomCodec::str($cmd, '00001000'));
        // CommandGroupLength = bytes después de su propio elemento.
        $this->assertSame(strlen($bytes) - 12, unpack('V', $cmd['00000000'])[1]);
    }

    public function test_implicit_con_secuencias_anidadas(): void
    {
        $ds = DicomCodec::parse(DicomCodec::encodeImplicit([
            '00400252' => 'COMPLETED',
            '00400340' => [
                ['0020000E' => '2.25.1', '00081140' => [['00081155' => '2.25.11'], ['00081155' => '2.25.12']]],
            ],
        ]), false);

        $this->assertSame('COMPLETED', DicomCodec::str($ds, '00400252'));
        $series = DicomCodec::items($ds, '00400340');
        $this->assertCount(1, $series);
        $this->assertCount(2, DicomCodec::items($series[0], '00081140'));
        $this->assertSame('2.25.12', DicomCodec::str(DicomCodec::items($series[0], '00081140')[1], '00081155'));
    }

    public function test_explicit_con_secuencia_de_longitud_definida(): void
    {
        // (0040,0252) CS "IN PROGRESS " y (0040,0270) SQ con un ítem de longitud definida con (0008,0050) SH.
        $inner = pack('vv', 0x0008, 0x0050).'SH'.pack('v', 4).'A001';
        $item = pack('vvV', 0xFFFE, 0xE000, strlen($inner)).$inner;
        $bytes = pack('vv', 0x0040, 0x0252).'CS'.pack('v', 12).'IN PROGRESS '
            .pack('vv', 0x0040, 0x0270).'SQ'."\0\0".pack('V', strlen($item)).$item;

        $ds = DicomCodec::parse($bytes, true);
        $this->assertSame('IN PROGRESS', DicomCodec::str($ds, '00400252'));
        $this->assertSame('A001', DicomCodec::str(DicomCodec::items($ds, '00400270')[0], '00080050'));
    }
}

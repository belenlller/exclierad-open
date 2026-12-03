<?php

namespace Tests\Unit;

use App\Domain\Media\DicomUid;
use App\Domain\Media\PacsStoreClient;
use Tests\TestCase;

/** Piezas sin DCMTK: UIDs propios y el reporte de dcmsend. */
class MediaHelpersTest extends TestCase
{
    public function test_uid_propio_es_2_25_valido_y_unico(): void
    {
        config(['medios.uid_root' => '']);
        $a = DicomUid::generate();
        $b = DicomUid::generate();
        $this->assertStringStartsWith('2.25.', $a);
        $this->assertTrue(DicomUid::valid($a));
        $this->assertNotSame($a, $b);
        $this->assertLessThanOrEqual(64, strlen($a));
        $this->assertFalse(DicomUid::valid('1.02.3'));
        config(['medios.uid_root' => '1.3.6.1.4.1.99999']);
        $this->assertStringStartsWith('1.3.6.1.4.1.99999.', DicomUid::generate());
    }

    public function test_reporte_de_dcmsend(): void
    {
        $report = "Detailed Report on the Transfer of Instances\n\nNumber        : 1\nFilename      : /x/a.dcm\nDIMSE Status  : 0x0000 (Success)\n\n"
            ."Number        : 2\nFilename      : /x/b.dcm\nDIMSE Status  : 0xA700 (Refused: Out of resources)\n\n"
            ."Number        : 3\nFilename      : /x/c.dcm\nDIMSE Status  : 0xB000 (Warning)\n";
        $this->assertSame(['/x/a.dcm' => 'success', '/x/b.dcm' => 'failure', '/x/c.dcm' => 'success'], PacsStoreClient::parseReport($report));
    }
}

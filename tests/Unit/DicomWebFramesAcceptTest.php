<?php

namespace Tests\Unit;

use App\Domain\Pacs\DicomWebProxy;
use Tests\TestCase;

/** Cédula 62: el proxy pide los cuadros comprimidos según la configuración, sin pasar por encima del cliente. */
class DicomWebFramesAcceptTest extends TestCase
{
    private const FRAME = 'studies/1.2.3/series/1.2.3.1/instances/1.2.3.1.1/frames/1';

    private const OHIF = 'multipart/related; type=application/octet-stream; transfer-syntax=*';

    public function test_sin_configuracion_no_cambia_nada(): void
    {
        config(['viewer.frames_transfer_syntax' => '']);
        $this->assertSame(self::OHIF, (new DicomWebProxy)->framesAccept(self::FRAME, self::OHIF));
    }

    public function test_con_jpeg_ls_pide_los_cuadros_comprimidos(): void
    {
        config(['viewer.frames_transfer_syntax' => '1.2.840.10008.1.2.4.80']);
        $proxy = new DicomWebProxy;

        $this->assertSame('multipart/related; type="application/octet-stream"; transfer-syntax=1.2.840.10008.1.2.4.80',
            $proxy->framesAccept(self::FRAME, self::OHIF));
        $this->assertSame('multipart/related; type="application/octet-stream"; transfer-syntax=1.2.840.10008.1.2.4.80',
            $proxy->framesAccept(self::FRAME, 'multipart/related; type="application/octet-stream"'));
        // El cliente que exige una sintaxis concreta se respeta.
        $this->assertSame('multipart/related; type=application/octet-stream; transfer-syntax=1.2.840.10008.1.2.1',
            $proxy->framesAccept(self::FRAME, 'multipart/related; type=application/octet-stream; transfer-syntax=1.2.840.10008.1.2.1'));
        // Solo los cuadros: la instancia completa y el bulkdata siguen como estaban.
        $this->assertSame(self::OHIF, $proxy->framesAccept('studies/1.2.3/series/1.2.3.1/instances/1.2.3.1.1', self::OHIF));
    }

    public function test_un_valor_fuera_de_la_lista_se_ignora(): void
    {
        config(['viewer.frames_transfer_syntax' => '1.2.840.10008.1.2.4.90"; boundary=x']);
        $this->assertSame(self::OHIF, (new DicomWebProxy)->framesAccept(self::FRAME, self::OHIF));
    }
}

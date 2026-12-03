<?php

namespace Tests\Unit;

use App\Domain\Pacs\DicomModalities;
use App\Domain\Pacs\DicomStudyData;
use App\Domain\Pacs\NameMatcher;
use PHPUnit\Framework\TestCase;

/** Normalización de nombres DICOM, fechas y modalidades para el ligado PACS (nombres ficticios). */
class PacsNameMatcherTest extends TestCase
{
    public function test_normaliza_acentos_caret_orden_y_particulas(): void
    {
        $this->assertSame(['PEREZ', 'GARCIA', 'MARIA', 'JOSE', 'PENA'], NameMatcher::tokens('PÉREZ  GARCÍA^MARÍA JOSÉ DE LA PEÑA'));
        $this->assertSame(['PENA', 'NUNEZ', 'JOSE'], NameMatcher::tokens('PEÃ‘A NUÃ‘EZ^JOSÃ‰'), 'UTF-8 leído como Windows-1252');
        $this->assertSame([], NameMatcher::tokens(null));
    }

    public function test_coincide_sin_importar_el_orden_y_con_un_error_de_dedo(): void
    {
        $dicom = NameMatcher::tokens('GONZALES RUIZ^ANA');
        $this->assertTrue(NameMatcher::agrees($dicom, NameMatcher::tokens('Ana González Ruiz')));
        $this->assertTrue(NameMatcher::agrees(NameMatcher::tokens('RUIZ ANA'), NameMatcher::tokens('Ana González Ruiz')));
    }

    public function test_no_coincide_con_una_sola_palabra_ni_con_nombres_cortos_distintos(): void
    {
        $this->assertFalse(NameMatcher::agrees(NameMatcher::tokens('RUIZ^PEDRO'), NameMatcher::tokens('Ana González Ruiz')));
        $this->assertFalse(NameMatcher::agrees(NameMatcher::tokens('LUNA^ANA'), NameMatcher::tokens('Lina Luna Paz')), 'ANA/LINA: palabra corta, sin tolerancia');
        $this->assertFalse(NameMatcher::agrees([], NameMatcher::tokens('Ana Ruiz')));
    }

    public function test_fechas_dicom(): void
    {
        $this->assertSame('1980-03-15', DicomStudyData::dicomDate('19800315'));
        $this->assertNull(DicomStudyData::dicomDate('19000101'), '1900-01-01 es «sin dato»');
        $this->assertNull(DicomStudyData::dicomDate('20231340'));
        $this->assertNull(DicomStudyData::dicomDate(''));
    }

    public function test_modalidades_y_descripciones(): void
    {
        $this->assertEqualsCanonicalizing(['RM', 'MR'], DicomModalities::appCodes(['MR', 'SR', 'PR']));
        $this->assertSame([], DicomModalities::appCodes(['SR', 'DOC']));
        $this->assertContains('RODILLA', DicomModalities::descriptionTokens('Knee T1 SAG'));
        $this->assertNotContains('SAG', DicomModalities::descriptionTokens('Knee T1 SAG'));
    }
}

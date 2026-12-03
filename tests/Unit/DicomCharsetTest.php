<?php

namespace Tests\Unit;

use App\Domain\Pacs\Viewer\DicomCharset;
use App\Domain\Pacs\Viewer\DicomXml;
use PHPUnit\Framework\TestCase;

/** Juego de caracteres del GSPS del visor (M-001): cuándo es Latin-1, cuándo UTF-8 y cómo se lleva el texto. */
class DicomCharsetTest extends TestCase
{
    public function test_el_espanol_cabe_en_latin1_y_elige_iso_ir_100(): void
    {
        $this->assertSame(DicomCharset::LATIN1, DicomCharset::forIdentity(['NÚÑEZ ARGÜELLES^JESÚS', 'FANT-77', 'ÁLVAREZ^ÓSCAR', '', null]));
        $this->assertSame(DicomCharset::LATIN1, DicomCharset::forIdentity(['PEÑA^MARÍA JOSÉ', 'Ç', '¿Ü?']));
        $this->assertSame(DicomCharset::LATIN1, DicomCharset::forIdentity([]));
    }

    public function test_una_letra_fuera_de_latin1_en_la_identidad_elige_iso_ir_192(): void
    {
        $this->assertSame(DicomCharset::UTF8, DicomCharset::forIdentity(['NÚÑEZ^JESÚS', 'ŁUKASZ']));
        $this->assertSame(DicomCharset::UTF8, DicomCharset::forIdentity(['山田^太郎']));
        // Los controles C1 (U+0080 a U+009F) no son del repertorio de ISO_IR 100.
        $this->assertFalse(DicomCharset::fitsLatin1("A\u{0085}B"));
    }

    public function test_una_letra_descompuesta_cabe_al_componerla(): void
    {
        // «é» escrita como «e» más acento combinante (NFD), como llega a veces de un texto pegado.
        $this->assertSame(DicomCharset::LATIN1, DicomCharset::forIdentity(["Jose\u{0301}"]));
        $this->assertSame('José', DicomCharset::toLatin1("Jose\u{0301}"));
    }

    public function test_el_texto_fuera_de_latin1_se_translitera_sin_inventar_separadores(): void
    {
        $this->assertSame('NÓDULO ÚNICO >= 5 mm -> control', DicomCharset::toLatin1('NÓDULO ÚNICO ≥ 5 mm → control'));
        $this->assertSame('<= 3 cm, ~ 2 cm, 10 µm', DicomCharset::toLatin1('≤ 3 cm, ≈ 2 cm, 10 μm'));
        $this->assertSame('"quiste" - simple...', DicomCharset::toLatin1('“quiste” – simple…'));
        $this->assertSame('Lukasz Zak', DicomCharset::toLatin1('Łukasz Żak'));
        // Sin equivalente: «?», nunca vacío ni «\», «^» o «=» (separadores de valores y de nombres DICOM).
        $this->assertSame('Masa ? 2 cm', DicomCharset::toLatin1('Masa 😀 2 cm'));
        $this->assertSame('? ?', DicomCharset::toLatin1("\u{2216} \u{02C6}"));
        // Lo que ya está en Latin-1 no cambia, incluidos «½», «°», «±» y «×».
        $this->assertSame('½ 37 °C ± 0.5, 3 × 4', DicomCharset::toLatin1('½ 37 °C ± 0.5, 3 × 4'));
        foreach (['≥ → “x” 😀 Ł 山', "e\u{0301}\u{0085}"] as $s) {
            $this->assertTrue(DicomCharset::fitsLatin1(DicomCharset::toLatin1($s)), $s);
        }
    }

    public function test_dicomxml_declara_el_juego_y_recorta_despues_de_transliterar(): void
    {
        $latin = new DicomXml(DicomCharset::LATIN1);
        $utf = new DicomXml;
        $this->assertSame(DicomCharset::LATIN1, $latin->charset);
        $this->assertSame(DicomCharset::UTF8, $utf->charset);
        // «≥» se vuelve «>=» y el recorte cuenta ya la forma larga.
        $this->assertSame('a >', $latin->text('a ≥ b', 3));
        $this->assertSame('a ≥', $utf->text('a ≥ b', 3));

        // (0008,0005) va primero en el data-set, con el juego elegido; el texto PN se lleva a Latin-1.
        $latin->el($latin->root(), '0010,0010', 'PN', 'ŁUKASZ^NÚÑEZ');
        $latin->el($latin->root(), '0008,0060', 'CS', 'PR');
        $path = tempnam(sys_get_temp_dir(), 'xml-');
        $latin->save($path);
        $xml = (string) file_get_contents($path);
        @unlink($path);
        $first = strpos($xml, 'tag="0008,0005"');
        $this->assertNotFalse($first);
        $this->assertLessThan(strpos($xml, 'tag="0010,0010"'), $first);
        $this->assertStringContainsString('>ISO_IR 100<', $xml);
        $this->assertStringContainsString('>LUKASZ^NÚÑEZ<', $xml);
        $this->assertSame(1, substr_count($xml, 'tag="0008,0005"'));
    }
}

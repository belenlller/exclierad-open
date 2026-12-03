<?php

declare(strict_types=1);

namespace App\Domain\Pacs\Viewer;

use Illuminate\Support\Str;
use Normalizer;

/**
 * Juego de caracteres (0008,0005) del estado de presentación (GSPS) que escribe el visor y cómo se lleva su texto a
 * ese juego. La razón completa está en docs/DICOM_CONFORMANCE_STATEMENT.md, sección 5.
 *
 *  - ISO_IR 100 (Latin-1) cuando la identidad copiada de las imágenes (paciente, médico, folios) cabe en Latin-1.
 *    Todo el español cabe; la worklist del RIS se publica así (`DICOM_MWL_CHARSET`), y es el único juego, además
 *    de ASCII, que entiende el verificador de VR de `dcmpschk` (DCMTK 3.7). Con ISO_IR 192 ese verificador lee
 *    los bytes UTF-8 como Latin-1 y rechaza Á, É, Í, Ó, Ú, Ñ y Ü en mayúsculas (sus bytes caen en 0x80 a 0x9F).
 *  - El texto que pone el visor (anotaciones, etiqueta, autor) se lleva al repertorio de Latin-1: lo que no cabe
 *    se translitera («≥» → «>=»), porque xml2dcm lo escribiría como «&#8805;» sin avisar.
 *  - ISO_IR 192 (UTF-8) solo si la identidad trae letras fuera de Latin-1, para no alterar el nombre del paciente.
 *
 * El texto sigue en UTF-8 dentro del XML: xml2dcm lo convierte al juego que declara (0008,0005).
 */
final class DicomCharset
{
    public const LATIN1 = 'ISO_IR 100';

    public const UTF8 = 'ISO_IR 192';

    /** VR de texto a los que aplica (0008,0005). */
    public const TEXT_VRS = ['SH', 'LO', 'ST', 'LT', 'UT', 'PN', 'UC'];

    /** Fuera de Latin-1: ASCII y U+00A0 a U+00FF quedan; U+0080 a U+009F (controles C1) no son de ISO_IR 100. */
    private const OUTSIDE_LATIN1 = '/[^\x{0000}-\x{007F}\x{00A0}-\x{00FF}]/u';

    /** Símbolos de uso clínico que Str::ascii deja vacíos o cambia de sentido. */
    private const SYMBOLS = [
        '≥' => '>=', '≤' => '<=', '≠' => '<>', '≈' => '~', '∼' => '~',
        '→' => '->', '←' => '<-', '↔' => '<->',
        '−' => '-', '‑' => '-', '–' => '-', '—' => '-',
        '•' => '-', '′' => "'", '″' => '"',
        'μ' => 'µ', // la mu griega del teclado es el micro de Latin-1
        "\u{2009}" => ' ', "\u{202F}" => ' ', "\u{200B}" => '',
    ];

    /**
     * ISO_IR 100 si toda la identidad cabe en Latin-1; si no, ISO_IR 192.
     *
     * @param  iterable<string|null>  $identity
     */
    public static function forIdentity(iterable $identity): string
    {
        foreach ($identity as $value) {
            if (! self::fitsLatin1(self::nfc((string) $value))) {
                return self::UTF8;
            }
        }

        return self::LATIN1;
    }

    public static function fitsLatin1(string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8') && preg_match(self::OUTSIDE_LATIN1, $value) === 0;
    }

    /** El texto, todavía en UTF-8, con solo caracteres de Latin-1; lo demás transliterado o «?». */
    public static function toLatin1(string $value): string
    {
        $value = self::nfc($value);
        if (self::fitsLatin1($value)) {
            return $value;
        }

        return (string) preg_replace_callback(self::OUTSIDE_LATIN1, fn (array $m) => self::SYMBOLS[$m[0]] ?? self::ascii($m[0]), $value);
    }

    /** Una letra fuera de Latin-1 en ASCII (Ł → L); «?» si no hay equivalente o si saldría un separador DICOM. */
    private static function ascii(string $char): string
    {
        $t = Str::ascii($char);

        return $t !== '' && preg_match('/^[\x20-\x7E]+$/', $t) === 1 && strpbrk($t, '\\^=') === false ? $t : '?';
    }

    /** Forma compuesta (NFC): una «é» escrita como «e» más acento cabe en Latin-1; bytes inválidos se reemplazan. */
    private static function nfc(string $value): string
    {
        $value = mb_scrub($value, 'UTF-8');
        $normal = Normalizer::normalize($value, Normalizer::FORM_C);

        return is_string($normal) ? $normal : $value;
    }
}

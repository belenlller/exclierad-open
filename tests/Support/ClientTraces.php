<?php

namespace Tests\Support;

/**
 * Detector de rastros de clientes por HUELLAS (sin la lista en claro).
 *
 * La prueba de rastros necesita saber qué nombres buscar, pero escribirlos aquí revelaría justo lo
 * que se quiere ocultar. Por eso el repositorio solo guarda la huella SHA-256 de cada término ya
 * normalizado (minúsculas, sin acentos, sin espacios ni signos), con una sal fija. La lista en claro
 * vive fuera del repositorio, con quien mantiene el producto.
 *
 * Cómo busca:
 *  - Parte el texto en palabras (letras y dígitos), separando también camelCase y el paso de letra a
 *    dígito: «ClinicaNorte», «clínica-norte» y «Clínica Norte» dan la misma secuencia.
 *  - COMPLETOS: una o varias palabras seguidas cuya unión normalizada es exactamente el término.
 *  - PREFIJOS_FRASE: el inicio de una o varias palabras seguidas («Clínica del Nor…»).
 *  - PREFIJOS_PALABRA: el inicio de una sola palabra escrita sin separadores («Ejemplom…»).
 *
 * PERMITIDOS: frases públicas que contienen un término de la lista y sí pueden aparecer tal cual (el
 * titular de los derechos en el aviso de licencia y la URL pública del repositorio). Se quitan de cada
 * línea antes de buscar; cualquier otra forma del término (solo el nombre, solo el apellido) sigue
 * contando como rastro.
 *
 * Límite conocido: una huella no resiste un ataque de diccionario. Quien pruebe candidatos puede
 * confirmar un término corto o adivinable. Sirve para no publicar la lista, no para hacerla secreta.
 *
 * Para agregar un término: `php tools/rastros/huella.php completo "Nombre"` imprime su huella y su
 * longitud; se pegan aquí sin el texto.
 */
final class ClientTraces
{
    /** Sal fija: cambia todas las huellas si se cambia (hay que regenerarlas con tools/rastros/huella.php). */
    public const SAL = 'exclierad-rastros-v1|';

    /** Frases públicas que se quitan antes de buscar (ver arriba). Se comparan sin distinguir mayúsculas. */
    public const PERMITIDOS = [
        'Gustavo Alberto Morales Fierro',
        'github.com/belenlller/exclierad-open',
    ];

    /** Palabras seguidas que se unen como máximo para comparar. */
    private const MAX_PALABRAS = 8;

    /** @var array<string, true> huella => true */
    private const COMPLETOS = [
        '2fd79db3a70ff674f401da2036d05fc7fddfda34c0f7394413dba96c4d14fa95' => true,
        '06eecba467c41739db2aa79310510fcaa09a6a40ca9a2c93025fec5d28f5bd4a' => true,
        'f270b8d43393437fbde84e660e1a25de942717966e9af0191646ed20a7b37606' => true,
        'ef105e42014b3778f2f82051d186a5e2e63b8834e5075170a377b08c9fbf58a1' => true,
        'c19e0ceeacf240d557a1f89c2e5137bf17f66368f2ccaec3d162a9456e14dfe7' => true,
        '876710dde9d86ffbbc1bc577d2cf7d3964ae43fb6c92af524006df1f97ce5f82' => true,
        'e016d780514eae360ff47dbb6c86c5b87e776c490bf6c32a8a291dc61a0fc501' => true,
        'ce46f02f545be0558d193fac82b273796612f1ac6110b2bdaa8dd62d41d3cd39' => true,
        'bb21ff3e5799502c0ba307dc21fa2b00198f28d3b31052cd5a45bbbf81c08feb' => true,
        'ad3d0163926c62899b3418e2824664b80923a7379e55af1ff416c4ca2bdacbd6' => true,
        'd30a7e7f2e7288bff896252c51b287232cb5b19ccd3304a7f9166bb7a47b9a56' => true,
        'befcc235837182f646f7edf6425cb1f5b3641607ab0e61e086b74e6bffda2b55' => true,
        '8c8a8c3aa539c459fa2c99cb0781c199c0eaf80a51a2ce8c11dbb8af15e5444b' => true,
        '6377ff398449cff304b103f2653a1a3fa130fd60157856bf0382c3c014af3965' => true,
        '23ac63e2394ef34810ff3d2d85e82e1beae8f9e7c10dcc78da4dae87291785ed' => true,
        'eec09a1b50e209c4e5949473be32513b33e08029500f908fdb013ed89dc268a1' => true,
        '95112e3faaf5b96e88bd06e71c9326838268f5e5917236aab58561280ac5a916' => true,
        'e3335f911d9609816dacd8e9f1ceb4d54745a7618c378a86a3860928dfbf7f3c' => true,
        '5de487e7f4f983429ffe058538c0dacaedbf69e54b7a04910c453be4bf81c0e2' => true,
        '312fd67eac02c41fa8ea392504b686d908365879b4e7e9735765073604bd85a9' => true,
        'dc76cbfacf72ad09e5b2f12876be3d01fc1018c0a55a5a12639534be69d8ef29' => true,
        'fda99b450d4e7e6f945950167f10f8f07caf029c1757ddc6c7ba189346077f23' => true,
        '4eece46aa9c9a5cc7ab658cb71d91078b5d3e14154948fdc1f1f07ce0729185c' => true,
        'a3a6e6f77a84a281c428da6de15cdcc532fa5b8a028a3aac1dd2d955600bbbe7' => true,
        '22672da5cdceb889838acf3c66c6849ddc9950d6a5e53f395a14561e66aed972' => true,
        '221ec2a33afd0fe860b6ce3d7f3e55a1863f14d6684b8091ccd7787d0aad6e23' => true,
        '42419f460bcd66c01ac8eea5b8b72d26cc7623a074295ee0900cbcc78ac5d65d' => true,
        '2d5caffe4519840f2c2fa36a6fd9f25ebed7c3d82abbabd9e6463326868bd694' => true,
        'a5778b42c8692540499525225c6489aa0496d9eff7a6fb065b8130bb75ffb761' => true,
        '5092e5446c3a1ae2747aaa00b93bf69d71239092820c61b29cab7ef01daa9c9c' => true,
        '7ba53225e6308881f5852513fe515fe5961a35d28947847755c77494b7683044' => true,
        'd5c4a27e883d1606f3793678fe1862be8536cf6d7b72718c9d7c34496e8b58b3' => true,
        '476a6794aefa4950d61e78418db7d25592e6a7f3d2925a88a075fa942af55ab3' => true,
        '22e84bf10b56170e7daa11c364e6d370c33799d17d9dac804957b793cbcbc9d6' => true,
        '710d63353e9117d046a5000f28c3f938f0a808934b08ead02fee8037552092b0' => true,
        '6032b6de984d912e07f8dab074d090204bc5ab5acf41730502acb8242be5d90e' => true,
        '156c7fad3412f9e1b36ddc4a752827ad062eb3227adc190a5e47ae723df9a660' => true,
        '077695becd7d939f37f6ce40a1e142ab8018a59e04665c3f561e82fd23e6792c' => true,
        'ecaa8b83942647f90ddaa8ef1db4cb45cf0c6fa0fcb5baf06aa3394ddd506a80' => true,
        '3681c5200375983d6b5cfe64f8369fddb79f6a1edefd2145c7349b81ea1a5b29' => true,
        '5bcfaedc86231abe4d11cbf5fc85b1e07b7cd510a6a66b7e1def39a7c6542323' => true,
        '301cfb28305eb720c5edac4c31a4ea70afd409c3ba244cf87ab80b1bb4bec593' => true,
    ];

    /** @var array<int, array<string, true>> longitud del prefijo => [huella => true] */
    private const PREFIJOS_FRASE = [
        18 => ['1cbe4ff8d0427cf715a661917703eac346aee85043aafff7cb74fca4277780cc' => true],
        26 => ['42d24314fb20d0188f38d29dfd3b5e9489e4aad5268c64105c26b4a80057773b' => true],
    ];

    /** @var array<int, array<string, true>> longitud del prefijo => [huella => true] */
    private const PREFIJOS_PALABRA = [
        9 => ['3919ace6e2cfe3d4bb02348140129ccfeb7ce269eea6c6a426a53346d2832ba2' => true],
    ];

    /** @var array<int, true> longitudes (caracteres normalizados) de los términos completos; filtra antes de calcular huellas */
    private const LONGITUDES = [
        3 => true, 4 => true, 5 => true, 6 => true, 7 => true, 8 => true, 9 => true, 10 => true, 12 => true, 13 => true, 14 => true, 15 => true, 18 => true,
    ];

    /** Minúsculas y sin acentos (á → a, ñ → n, ü → u). */
    public static function fold(string $text): string
    {
        $text = mb_strtolower(mb_scrub($text, 'UTF-8'), 'UTF-8');
        if (class_exists(\Normalizer::class)) {
            $text = (string) \Normalizer::normalize($text, \Normalizer::FORM_D);

            return (string) preg_replace('/\p{Mn}+/u', '', $text);
        }

        return strtr($text, [
            'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
            'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i', 'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o', 'õ' => 'o',
            'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u', 'ñ' => 'n', 'ç' => 'c',
        ]);
    }

    /** Forma normalizada de un término: sin acentos, minúsculas y solo [a-z0-9]. */
    public static function normalize(string $term): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '', self::fold($term));
    }

    /** Huella de un término ya escrito como se escribe («Clínica Norte»). */
    public static function fingerprint(string $term): string
    {
        return self::hash(self::normalize($term));
    }

    private static function hash(string $normalized): string
    {
        return hash('sha256', self::SAL.$normalized);
    }

    /**
     * Rastros en un texto. Devuelve «línea N: «texto»» por cada coincidencia (el texto es la forma
     * normalizada de lo que se encontró, para poder corregirlo); lista vacía si no hay.
     *
     * @return list<string>
     */
    public static function find(string $text): array
    {
        $hallazgos = [];
        $palabras = [];   // palabras normalizadas, en orden
        $lineas = [];     // línea de cada palabra
        $prefijos = self::PREFIJOS_PALABRA !== [];

        $permitidos = self::permitidos();

        // Línea por línea para no cargar en memoria un arreglo por palabra (los catálogos CIE pesan MB).
        foreach (preg_split('/\n/', mb_scrub($text, 'UTF-8')) ?: [] as $numero => $linea) {
            if ($permitidos !== null) {
                $linea = (string) preg_replace($permitidos, ' ', $linea);
            }
            if ($linea === '' || ! preg_match('/[\p{L}\p{N}]/u', $linea)) {
                continue;
            }
            // Separa camelCase y letra/dígito antes de normalizar: «ClinicaNorte» y «Clínica Norte» quedan iguales.
            $partida = (string) preg_replace('/(?<=\p{Ll})(?=\p{Lu})|(?<=\p{L})(?=\p{N})|(?<=\p{N})(?=\p{L})/u', ' ', $linea);
            preg_match_all('/[a-z0-9]+/', self::fold($partida), $m);
            foreach ($m[0] as $palabra) {
                $palabras[] = $palabra;
                $lineas[] = $numero + 1;
            }

            // Prefijos dentro de una sola palabra escrita sin separadores (sin partir camelCase).
            if ($prefijos) {
                preg_match_all('/[a-z0-9]+/', self::fold($linea), $m2);
                foreach ($m2[0] as $palabra) {
                    foreach (self::PREFIJOS_PALABRA as $l => $huellas) {
                        if (strlen($palabra) >= $l && isset($huellas[self::hash(substr($palabra, 0, $l))])) {
                            $hallazgos[] = self::donde($numero + 1, substr($palabra, 0, $l).'…');
                        }
                    }
                }
            }
        }

        // Una o varias palabras seguidas (pueden cruzar el salto de línea, como un nombre partido).
        $maxLongitud = max(array_merge(array_keys(self::LONGITUDES), array_keys(self::PREFIJOS_FRASE), [0]));
        $n = count($palabras);
        for ($i = 0; $i < $n; $i++) {
            $union = '';
            for ($j = $i; $j < $n && $j < $i + self::MAX_PALABRAS; $j++) {
                $antes = strlen($union);
                $union .= $palabras[$j];
                $largo = strlen($union);

                if (isset(self::LONGITUDES[$largo]) && isset(self::COMPLETOS[self::hash($union)])) {
                    $hallazgos[] = self::donde($lineas[$i], $union);
                }
                foreach (self::PREFIJOS_FRASE as $l => $huellas) {
                    if ($antes < $l && $l <= $largo && isset($huellas[self::hash(substr($union, 0, $l))])) {
                        $hallazgos[] = self::donde($lineas[$i], substr($union, 0, $l).'…');
                    }
                }
                if ($largo >= $maxLongitud) {
                    break;
                }
            }
        }

        return $hallazgos;
    }

    /** Expresión que reconoce las frases permitidas con cualquier separador entre sus palabras; null si no hay. */
    private static function permitidos(): ?string
    {
        $frases = array_filter(array_map(function (string $frase): string {
            preg_match_all('/[\p{L}\p{N}]+/u', $frase, $m);

            return implode('[^\p{L}\p{N}]+', array_map(fn ($p) => preg_quote($p, '/'), $m[0]));
        }, self::PERMITIDOS));

        return $frases === [] ? null : '/(?<![\p{L}\p{N}])(?:'.implode('|', $frases).')(?![\p{L}\p{N}])/iu';
    }

    private static function donde(int $linea, string $encontrado): string
    {
        return 'línea '.$linea.': «'.$encontrado.'»';
    }
}

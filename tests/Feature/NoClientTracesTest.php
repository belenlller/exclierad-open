<?php

namespace Tests\Feature;

use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Support\ClientTraces;
use Tests\TestCase;

/**
 * NINGÚN RASTRO DE CLIENTES REALES EN EL PRODUCTO.
 *
 * Los demos se enseñan a centros que compiten entre sí: en el repositorio no puede quedar el nombre
 * de ningún cliente ni prospecto, sus sedes, convenios, equipos o direcciones, ni nombres de personas
 * del equipo o rutas internas de servidores. Falla en cuanto reaparece uno, en el contenido o en el
 * nombre de un archivo, en cualquier carpeta del repositorio (también en tests/ y docs/).
 *
 * La lista no está aquí en claro: son huellas (Tests\Support\ClientTraces). Para agregar un término,
 * `php tools/rastros/huella.php completo "Nombre"` y pegar la huella en ClientTraces. Las únicas frases que
 * pueden contener un término de la lista son las públicas de ClientTraces::PERMITIDOS.
 */
class NoClientTracesTest extends TestCase
{
    /** Carpetas que no se revisan: dependencias, compilados y datos locales. */
    private const EXCLUIDAS = ['.git', 'vendor', 'node_modules', 'storage', 'bootstrap/cache', 'public/build'];

    /** El visor OHIF compilado es de terceros (ver THIRD-PARTY-NOTICES.md); solo se revisa la capa propia. */
    private const OHIF = 'public/ohif/';

    private const OHIF_PROPIO = 'public/ohif/exclie/';

    /** Binarios: solo se revisa su nombre. */
    private const BINARIOS = ['png', 'jpg', 'jpeg', 'gif', 'ico', 'webp', 'ttf', 'otf', 'woff', 'woff2', 'wasm', 'sqlite', 'zip', 'pdf', 'dcm'];

    public function test_no_reaparecen_nombres_ni_datos_de_clientes(): void
    {
        $hallazgos = [];

        foreach ($this->archivos() as $relativo => $ruta) {
            foreach (ClientTraces::find($relativo) as $h) {
                $hallazgos[] = "{$relativo} (nombre del archivo): {$h}";
            }
            if (in_array(strtolower(pathinfo($relativo, PATHINFO_EXTENSION)), self::BINARIOS, true)) {
                continue;
            }
            foreach (ClientTraces::find((string) file_get_contents($ruta)) as $h) {
                $hallazgos[] = "{$relativo}, {$h}";
            }
        }

        $this->assertSame([], $hallazgos, implode("\n", array_merge(
            ['Reapareció un rastro de clientes reales:'],
            array_map(fn ($h) => "  · {$h}", $hallazgos),
            ['',
                'Usa la marca (config/brand.php, helper brand()) para nombres visibles y datos',
                'ficticios en los seeders y en las pruebas (Sucursal Norte, Aseguradora Demo, ...).'],
        )));
    }

    public function test_no_hay_logotipos_de_clientes_en_public(): void
    {
        $imagenes = [];
        foreach ($this->archivos() as $relativo => $ruta) {
            if (! str_starts_with($relativo, 'public/')) {
                continue;
            }
            $nombre = basename($relativo);
            if (preg_match('/membrete/i', $nombre) || ClientTraces::find($nombre) !== []) {
                $imagenes[] = $relativo;
            }
        }

        $this->assertSame([], $imagenes);
    }

    public function test_la_huella_encuentra_un_termino_aunque_cambie_la_forma_de_escribirlo(): void
    {
        // Comprueba el detector con un término ficticio (no está en la lista): la normalización debe
        // dar la misma forma para todas las variantes, y una huella ajena no debe coincidir.
        $base = ClientTraces::normalize('Clínica Ficticia Norte');
        foreach (['clinica-ficticia-norte', 'ClinicaFicticiaNorte', 'CLÍNICA  FICTICIA NORTE', 'clinica_ficticia_norte'] as $variante) {
            $this->assertSame($base, ClientTraces::normalize($variante), $variante);
        }
        $this->assertSame(ClientTraces::fingerprint('Clínica Ficticia Norte'), ClientTraces::fingerprint('clinica ficticia-norte'));
        $this->assertSame([], ClientTraces::find('Clínica Ficticia Norte en una nota de prueba'));
    }

    public function test_las_frases_publicas_permitidas_pasan_pero_sus_partes_sueltas_no(): void
    {
        // El titular de los derechos y la URL del repositorio son públicos y pueden aparecer completos.
        foreach (ClientTraces::PERMITIDOS as $frase) {
            $this->assertSame([], ClientTraces::find("Aviso: {$frase}."), $frase);
            $this->assertSame([], ClientTraces::find(mb_strtoupper($frase)), $frase);
        }
        // Una parte suelta del nombre (sin escribirla aquí en claro) sigue siendo un rastro.
        [$titular] = ClientTraces::PERMITIDOS;
        $partes = explode(' ', $titular);
        $this->assertNotSame([], ClientTraces::find('decisión de '.$partes[0]));
        $this->assertNotSame([], ClientTraces::find('familia '.$partes[2].' '.$partes[3]));
        // La URL con otro repositorio tampoco pasa: el usuario de la URL es un rastro por sí solo.
        $usuario = explode('/', ClientTraces::PERMITIDOS[1])[1];
        $this->assertNotSame([], ClientTraces::find("https://github.com/{$usuario}/otro-repo"));
    }

    /** @return array<string, string> ruta relativa => ruta absoluta */
    private function archivos(): array
    {
        $raiz = base_path();
        $relativa = fn (\SplFileInfo $f): string => str_replace(DIRECTORY_SEPARATOR, '/', substr($f->getPathname(), strlen($raiz) + 1));
        // Poda carpetas enteras (vendor, node_modules...) sin recorrerlas.
        $filtro = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($raiz, RecursiveDirectoryIterator::SKIP_DOTS),
            function (\SplFileInfo $f) use ($relativa): bool {
                $relativo = $relativa($f);
                if (in_array($relativo, self::EXCLUIDAS, true)) {
                    return false;
                }
                // Del visor compilado solo entra la capa propia (y las carpetas que llevan a ella).
                if (str_starts_with($relativo.'/', self::OHIF) && $relativo.'/' !== self::OHIF) {
                    return str_starts_with($relativo.'/', self::OHIF_PROPIO);
                }

                return true;
            },
        );
        $lista = [];
        foreach (new RecursiveIteratorIterator($filtro) as $archivo) {
            $relativo = $relativa($archivo);
            if ($relativo === '.env' || str_starts_with($relativo, 'database/') && str_ends_with($relativo, '.sqlite')) {
                continue;
            }
            $lista[$relativo] = $archivo->getPathname();
        }
        ksort($lista);

        return $lista;
    }
}

<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * NINGÚN ARCHIVO DE SECRETOS DENTRO DEL ÁRBOL DEL REPO.
 *
 * Un respaldo de `.env` con otro nombre (`.env.bak`, `.env.copia`) que no está ignorado queda a
 * un `git add .` de entrar al historial con llaves vivas.
 *
 * Listar variantes una por una en `.gitignore` deja pasar cualquier nombre nuevo. Por eso el
 * patrón es amplio, con excepción para la plantilla, y esta prueba vigila las dos cosas: que no quede ningún archivo de secretos
 * suelto, y que la plantilla siga versionada.
 */
class NoSecretsInRepoTest extends TestCase
{
    /** Lo único que SÍ debe estar versionado: la plantilla, sin valores. */
    private const PLANTILLA = '.env.example';

    public function test_no_hay_archivos_de_entorno_sueltos_en_el_arbol(): void
    {
        $sueltos = [];

        foreach (glob(base_path('.env*')) ?: [] as $ruta) {
            $nombre = basename($ruta);

            if ($nombre === self::PLANTILLA) {
                continue;
            }

            // `.env` sí vive aquí en desarrollo, y está ignorado: lo que se persigue son las
            // COPIAS —respaldos, exportes, «por si acaso»— que nadie recuerda haber dejado.
            if ($nombre === '.env') {
                continue;
            }

            $sueltos[] = $nombre;
        }

        $this->assertSame([], $sueltos, implode("\n", array_merge(
            ['Archivos de entorno sueltos en la raíz del repo:'],
            array_map(fn ($n) => "  · {$n}", $sueltos),
            ['',
             'Un respaldo de `.env` con llaves vivas dentro del árbol está a un `git add .` de',
             'publicarse. Sácalo del repo. Y si sus llaves ya estuvieron ahí, ROTALAS: una',
             'credencial que tocó un respaldo compartido se rota, no sólo se borra.'],
        )));
    }

    public function test_el_gitignore_cubre_cualquier_variante_de_env(): void
    {
        $reglas = (string) file_get_contents(base_path('.gitignore'));

        $this->assertStringContainsString('.env.*', $reglas, 'El patrón amplio desapareció: un nombre nuevo volvería a colarse.');
        $this->assertStringContainsString('!'.self::PLANTILLA, $reglas, 'Sin la excepción, la plantilla dejaría de versionarse.');
    }

    public function test_el_gcloudignore_sigue_heredando_las_reglas_de_gitignore(): void
    {
        // `.gcloudignore` decide QUÉ SALE de la máquina hacia un bucket de Google al desplegar.
        //
        // Un `.gcloudignore` escrito a mano que no excluye `.env` sube las llaves vivas a Cloud
        // Build en cada despliegue. Se comprueba con `gcloud meta list-files-for-upload`.
        //
        // El `#!include:.gitignore` es lo que trae de vuelta las reglas de secretos. Si alguien
        // lo quita, la fuga vuelve y nada avisa. De ahí esta guardia.
        $ruta = base_path('.gcloudignore');
        $this->assertFileExists($ruta, implode("\n", [
            'Falta `.gcloudignore`. Sin él, gcloud genera uno que excluye `.gitignore`, y la',
            'guardia de secretos de este mismo archivo muere en el build con «Failed to open stream».',
        ]));

        $reglas = (string) file_get_contents($ruta);

        $this->assertStringContainsString('#!include:.gitignore', $reglas, implode("\n", [
            'El `.gcloudignore` dejó de heredar `.gitignore`.',
            '',
            'Eso significa que `.env` —con llaves vivas— se sube a Cloud Build en el siguiente',
            'despliegue, y nada lo avisa. Compruébalo con:',
            '    gcloud meta list-files-for-upload | grep -E \'^\\.env\'',
            'Debe devolver SÓLO `.env.example`.',
        ]));

        $this->assertStringNotContainsString('!.env', str_replace('!.env.example', '', $reglas),
            'Alguien agregó una excepción para un archivo de entorno que no es la plantilla.');
    }

    public function test_la_plantilla_sigue_versionada_y_sin_valores(): void
    {
        $ruta = base_path(self::PLANTILLA);
        $this->assertFileExists($ruta, 'Sin plantilla, nadie sabe qué variables necesita el sistema.');

        // Una plantilla con valores adentro deja de ser plantilla y pasa a ser una filtración.
        $sospechosas = [];
        foreach (preg_split('/\R/', (string) file_get_contents($ruta)) as $linea) {
            // Un `#` tras el `=` es un comentario, no un valor: la primera versión de esta
            // regla lo contaba y acusaba en falso a una variable que acababa de vaciarse.
            if (preg_match('/^\s*(APP_KEY|.*_(KEY|SECRET|TOKEN|PASSWORD))\s*=\s*([^\s#]+)/i', $linea, $m)
                && ! in_array(strtolower($m[3]), ['null', 'true', 'false', '""', "''"], true)) {
                $sospechosas[] = trim(explode('=', $linea)[0]);
            }
        }

        $this->assertSame([], $sospechosas, 'Variables con valor en la plantilla: '.implode(', ', $sospechosas));
    }
}

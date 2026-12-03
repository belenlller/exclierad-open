<?php

namespace Tests\Feature;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Segunda matriz, visor: los cálculos puros de la extensión (edad gestacional, SUV, plano de la imagen,
 * plantillas de columna, mastografía) se prueban con node --test. Esta prueba los corre dentro de la suite para
 * que no queden fuera de la comprobación obligatoria. Sin Node en el equipo, se salta.
 */
class VisorM2JsTest extends TestCase
{
    public function test_los_calculos_del_visor_pasan_sus_pruebas_de_node(): void
    {
        $node = (new ExecutableFinder)->find('node', null, ['/opt/homebrew/bin', '/usr/local/bin', getenv('HOME').'/.local/bin']);
        if ($node === null) {
            $this->markTestSkipped('Node no está instalado en este equipo.');
        }
        $files = glob(base_path('tests/js/visor-m2-*.test.mjs')) ?: [];
        $this->assertNotEmpty($files);

        $p = new Process([$node, '--test', '--test-reporter=tap', ...$files], base_path());
        $p->setTimeout(120);
        $p->run();

        $this->assertSame(0, $p->getExitCode(), $p->getOutput().$p->getErrorOutput());
        $this->assertMatchesRegularExpression('/# fail 0/', $p->getOutput());
    }
}

<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Las marcas de prospectos (logos y datos de empresas que aún no son clientes) nunca entran al repo
 * ni al deploy: `config/brands/*` y `public/brands/*` están en .gitignore (y .gcloudignore lo incluye).
 * Solo se permite el ejemplo ficticio.
 */
class ProspectBrandsNotTrackedTest extends TestCase
{
    public function test_git_no_rastrea_marcas_de_prospectos(): void
    {
        $root = base_path();
        if (! file_exists($root.'/.git')) { // en un worktree, .git es un archivo
            $this->markTestSkipped('Sin repositorio git (p. ej. dentro de la imagen).');
        }

        exec('git -C '.escapeshellarg($root).' ls-files config/brands public/brands database/demos', $files, $rc);
        $this->assertSame(0, $rc, 'git ls-files falló');

        $allowed = fn (string $f) => $f === 'config/brands/ejemplo.php' || $f === 'database/demos/.gitignore'
            || str_starts_with($f, 'public/brands/ejemplo/');
        $offending = array_values(array_filter($files, fn ($f) => ! $allowed($f)));

        $this->assertSame([], $offending, 'Marcas de prospectos rastreadas por git: '.implode(', ', $offending));
    }

    public function test_gitignore_cubre_las_carpetas_de_marcas(): void
    {
        $root = base_path();
        if (! file_exists($root.'/.git')) { // en un worktree, .git es un archivo
            $this->markTestSkipped('Sin repositorio git.');
        }

        foreach (['config/brands/centro-norte.php', 'public/brands/centro-norte/logo.png', 'database/demos/centro-norte.sqlite'] as $path) {
            exec('git -C '.escapeshellarg($root).' check-ignore -q '.escapeshellarg($path), $out, $rc);
            $this->assertSame(0, $rc, "$path debería estar ignorado por .gitignore");
        }
    }
}

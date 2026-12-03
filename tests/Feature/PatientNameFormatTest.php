<?php

namespace Tests\Feature;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * BM-09: «Apellidos, Nombre» sin espacio antes de la coma cuando falta el apellido materno. Las pantallas
 * usan resources/js/lib/patientName.js (probado con node --test tests/js/patientName.test.mjs); esta guardia
 * de archivo evita que vuelva el patrón «{{ …maternal_last_name }}, {{ …first_name }}».
 */
class PatientNameFormatTest extends TestCase
{
    public function test_ninguna_pantalla_arma_apellidos_coma_nombre_a_mano(): void
    {
        $offenders = [];
        foreach ((new Finder)->files()->in(resource_path('js'))->name('*.vue') as $file) {
            if (preg_match('/maternal_last_name[^}\n]*}}\s*,\s*{{/', $file->getContents())) {
                $offenders[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $offenders, 'Usar lastFirst() de @/lib/patientName.');
        $this->assertFileExists(resource_path('js/lib/patientName.js'));
    }

    public function test_bx11_el_servidor_tampoco_arma_apellidos_coma_nombre_a_mano(): void
    {
        $offenders = [];
        foreach ((new Finder)->files()->in(app_path())->name('*.php') as $file) {
            if (preg_match('/maternal_last_name}\s*,\s*{/', $file->getContents())) {
                $offenders[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $offenders, 'Usar Patient::lastFirst().');
    }
}

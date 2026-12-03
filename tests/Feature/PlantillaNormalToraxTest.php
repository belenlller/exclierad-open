<?php

namespace Tests\Feature;

use App\Models\ReportTemplate;
use Database\Seeders\ReportTemplatesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * «Normal — Tórax» (inventario del demo, 2026-11-23): sin faltas de ortografía ni hallazgos que no son
 * normales, y el seeder corrige la plantilla ya sembrada sin duplicarla.
 */
class PlantillaNormalToraxTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_texto_es_normal_y_sin_faltas(): void
    {
        (new ReportTemplatesSeeder)->run();
        $body = ReportTemplate::where('name', 'Normal — Tórax')->value('body');

        $this->assertNotNull($body);
        foreach (['disminucion', 'peluras', 'traquea', 'porcion', 'nodulos', 'estan', 'parénquimatosa', 'normolineo',
            'disminución de la densidad', 'desplazada', 'prominente', 'esclerosis'] as $mal) {
            $this->assertStringNotContainsStringIgnoringCase($mal, $body, $mal);
        }
        // Cada oración empieza con mayúscula.
        foreach (preg_split('/(?<=\.)\s+/u', trim($body)) as $oracion) {
            $this->assertMatchesRegularExpression('/^\p{Lu}/u', $oracion, $oracion);
        }
    }

    public function test_el_seeder_corrige_lo_ya_sembrado_sin_duplicar(): void
    {
        ReportTemplate::create(['scope' => 'global', 'name' => 'Normal — Tórax', 'body' => 'texto viejo con peluras', 'active' => true]);

        (new ReportTemplatesSeeder)->run();
        (new ReportTemplatesSeeder)->run();

        $this->assertSame(1, ReportTemplate::where('name', 'Normal — Tórax')->count());
        $this->assertStringNotContainsString('peluras', ReportTemplate::where('name', 'Normal — Tórax')->value('body'));
    }
}

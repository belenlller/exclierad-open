<?php

namespace Tests\Feature;

use App\Models\ReportTemplate;
use App\Models\StudyType;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\ReportTemplatesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Plantillas de «reporte normal» de ejemplo (database/data/report_templates.json): bien formadas, una
 * por lo menos para cada modalidad del catálogo de demostración, sembradas sin duplicar y ligadas al tipo
 * de estudio que nombran. Son ejemplos que cada instalación valida con su médico radiólogo.
 */
class PlantillasNormalesEjemploTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<array{key: string, name: string, body: string}> */
    private function plantillas(): array
    {
        return json_decode((string) file_get_contents(database_path('data/report_templates.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_el_archivo_tiene_la_estructura_que_espera_el_seeder(): void
    {
        $items = $this->plantillas();

        $this->assertNotEmpty($items);
        $this->assertTrue(array_is_list($items));
        foreach ($items as $it) {
            $this->assertSame(['key', 'name', 'body'], array_keys($it));
            foreach ($it as $campo => $valor) {
                $this->assertIsString($valor, $campo);
                $this->assertNotSame('', trim($valor), $campo);
            }
            $this->assertMatchesRegularExpression('/^[a-z0-9_]+$/', $it['key']);
            // Cada oración empieza con mayúscula y termina en punto.
            foreach (preg_split('/(?<=\.)\s+/u', trim($it['body'])) as $oracion) {
                $this->assertMatchesRegularExpression('/^\p{Lu}.*\.$/u', $oracion, "{$it['key']}: {$oracion}");
            }
        }
        $this->assertSame(count($items), count(array_unique(array_column($items, 'key'))), 'claves repetidas');
        $this->assertSame(count($items), count(array_unique(array_column($items, 'name'))), 'nombres repetidos');
    }

    public function test_siembra_todas_sin_duplicar_y_cubre_cada_modalidad(): void
    {
        $this->seed(DemoCatalogSeeder::class);
        (new ReportTemplatesSeeder)->run();
        (new ReportTemplatesSeeder)->run();

        $items = $this->plantillas();
        $sembradas = ReportTemplate::where('scope', 'global')->where('name', 'like', 'Normal — %')->get();
        $this->assertCount(count($items), $sembradas);

        // Cada modalidad del catálogo de demostración tiene al menos una plantilla ligada a uno de sus estudios.
        $modalidades = StudyType::whereIn('id', $sembradas->pluck('study_type_id')->filter())
            ->with('modality:id,code')->get()->pluck('modality.code')->unique()->sort()->values()->all();
        $esperadas = array_keys(DemoCatalogSeeder::MODALITIES);
        sort($esperadas);
        $this->assertSame($esperadas, $modalidades);

        $this->assertSame('Ultrasonido de tiroides',
            $sembradas->firstWhere('name', 'Normal — Ultrasonido de tiroides')?->studyType?->name);
    }

    public function test_sin_tipo_que_contenga_todas_las_palabras_queda_general(): void
    {
        $tipos = collect([
            new StudyType(['name' => 'Radiografía de tórax PA']),
            new StudyType(['name' => 'Tomografía de tórax simple']),
        ]);

        $this->assertSame('Radiografía de tórax PA', ReportTemplatesSeeder::studyTypeFor('Tórax', $tipos)?->name);
        $this->assertSame('Tomografía de tórax simple', ReportTemplatesSeeder::studyTypeFor('Tomografía de tórax', $tipos)?->name);
        $this->assertNull(ReportTemplatesSeeder::studyTypeFor('Resonancia magnética de rodilla', $tipos));
        $this->assertNull(ReportTemplatesSeeder::studyTypeFor('de y', $tipos));
    }
}

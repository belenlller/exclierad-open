<?php

namespace Database\Seeders;

use App\Models\ReportTemplate;
use App\Models\StudyType;
use Illuminate\Database\Seeder;

/**
 * Siembra las plantillas institucionales de «reporte normal» de database/data/report_templates.json
 * (lista de {key, name, body}), con el nombre «Normal — <name>». Idempotentes por nombre.
 *
 * Son EJEMPLOS escritos para este repositorio, sin datos de pacientes ni de ninguna institución: cada
 * instalación debe validarlos con su médico radiólogo antes de usarlos y adaptarlos a sus protocolos.
 *
 * Cada plantilla se liga al primer tipo de estudio cuyo nombre contiene todas las palabras
 * significativas (4 letras o más) del nombre de la plantilla; si ninguno las contiene, queda general
 * (sin tipo), que también se ofrece en cualquier estudio.
 */
class ReportTemplatesSeeder extends Seeder
{
    public function run(): void
    {
        $path = database_path('data/report_templates.json');
        if (! is_file($path)) {
            $this->command?->warn('ReportTemplatesSeeder: no hay report_templates.json; no se siembran plantillas.');

            return;
        }
        $items = json_decode(file_get_contents($path), true) ?: [];
        $types = StudyType::orderBy('id')->get(['id', 'name']);
        $n = 0;

        foreach ($items as $it) {
            if (! is_array($it) || trim((string) ($it['name'] ?? '')) === '' || trim((string) ($it['body'] ?? '')) === '') {
                continue;
            }

            ReportTemplate::updateOrCreate(
                ['scope' => 'global', 'name' => 'Normal — '.$it['name']],
                [
                    'user_id' => null,
                    'study_type_id' => self::studyTypeFor($it['name'], $types)?->id,
                    'body' => $it['body'],
                    'active' => true,
                ],
            );
            $n++;
        }
        $this->command?->info("ReportTemplatesSeeder: {$n} plantillas de ejemplo (validarlas con el médico radiólogo).");
    }

    /** Primer tipo de estudio cuyo nombre contiene todas las palabras de 4 letras o más del nombre dado. */
    public static function studyTypeFor(string $name, iterable $types): ?StudyType
    {
        $words = array_values(array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($name)) ?: [],
            fn (string $w) => mb_strlen($w) >= 4,
        ));
        if ($words === []) {
            return null;
        }
        foreach ($types as $type) {
            $haystack = mb_strtolower((string) $type->name);
            if (array_filter($words, fn (string $w) => ! str_contains($haystack, $w)) === []) {
                return $type;
            }
        }

        return null;
    }
}

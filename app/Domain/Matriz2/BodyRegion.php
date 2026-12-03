<?php

namespace App\Domain\Matriz2;

use App\Support\PatientSearch;

/**
 * Región corporal del procedimiento (matriz 2, renglón 53). Si nadie la marcó a mano, se propone a partir del
 * nombre del estudio o de la región de la cabecera DICOM (BodyPartExamined), sobre el mapa «cuerpo» del
 * generador de formularios (AnatomyMap, coordenadas relativas de 0 a 1). Mastografía usa el mapa «mama».
 */
final class BodyRegion
{
    /** Palabra clave (sin acentos) → [región, x, y] sobre el mapa «cuerpo» de 200 × 420. */
    private const KEYWORDS = [
        ['craneo', 'Cráneo', 0.5, 0.09], ['cerebr', 'Cráneo', 0.5, 0.09], ['head', 'Cráneo', 0.5, 0.09], ['skull', 'Cráneo', 0.5, 0.09],
        ['senos paranasales', 'Senos paranasales', 0.5, 0.1], ['orbita', 'Órbitas', 0.5, 0.08],
        ['cuello', 'Cuello', 0.5, 0.16], ['neck', 'Cuello', 0.5, 0.16], ['tiroid', 'Cuello', 0.5, 0.16], ['cervical', 'Columna cervical', 0.5, 0.16],
        ['torax', 'Tórax', 0.5, 0.3], ['chest', 'Tórax', 0.5, 0.3], ['pulmon', 'Tórax', 0.5, 0.3], ['corazon', 'Tórax', 0.5, 0.3], ['cardi', 'Tórax', 0.5, 0.3],
        ['dorsal', 'Columna dorsal', 0.5, 0.33], ['toracica', 'Columna dorsal', 0.5, 0.33],
        ['abdomen', 'Abdomen', 0.5, 0.45], ['abdom', 'Abdomen', 0.5, 0.45], ['higado', 'Abdomen', 0.5, 0.42], ['renal', 'Abdomen', 0.5, 0.45], ['rinon', 'Abdomen', 0.5, 0.45],
        ['lumbar', 'Columna lumbar', 0.5, 0.48],
        ['pelvi', 'Pelvis', 0.5, 0.55], ['cadera', 'Cadera', 0.38, 0.56], ['hip', 'Cadera', 0.38, 0.56], ['prostat', 'Pelvis', 0.5, 0.56], ['obstetric', 'Pelvis', 0.5, 0.53],
        ['hombro', 'Hombro', 0.27, 0.2], ['shoulder', 'Hombro', 0.27, 0.2], ['brazo', 'Brazo', 0.23, 0.3], ['codo', 'Codo', 0.2, 0.4], ['antebrazo', 'Antebrazo', 0.18, 0.47],
        ['muneca', 'Muñeca', 0.16, 0.54], ['mano', 'Mano', 0.15, 0.57],
        ['muslo', 'Muslo', 0.36, 0.68], ['femur', 'Muslo', 0.36, 0.68], ['rodilla', 'Rodilla', 0.37, 0.76], ['knee', 'Rodilla', 0.37, 0.76],
        ['pierna', 'Pierna', 0.38, 0.85], ['tobillo', 'Tobillo', 0.39, 0.93], ['ankle', 'Tobillo', 0.39, 0.93], ['pie', 'Pie', 0.39, 0.96], ['foot', 'Pie', 0.39, 0.96],
        ['columna', 'Columna', 0.5, 0.4], ['spine', 'Columna', 0.5, 0.4],
    ];

    /** @return array{map: string, marks: list<array{x: float, y: float, text: string}>}|null */
    public static function guess(string ...$texts): ?array
    {
        $haystack = ' '.PatientSearch::fold(implode(' ', array_filter($texts))).' ';
        if (trim($haystack) === '') {
            return null;
        }
        if (str_contains($haystack, 'mastograf') || str_contains($haystack, 'mama') || str_contains($haystack, 'breast')) {
            return ['map' => 'mama', 'marks' => [['x' => 0.26, 'y' => 0.5, 'text' => 'Mama derecha'], ['x' => 0.74, 'y' => 0.5, 'text' => 'Mama izquierda']]];
        }
        $marks = [];
        foreach (self::KEYWORDS as [$word, $label, $x, $y]) {
            if (str_contains($haystack, $word) && ! collect($marks)->contains('text', $label)) {
                $marks[] = ['x' => $x, 'y' => $y, 'text' => $label];
            }
        }

        return $marks === [] ? null : ['map' => 'cuerpo', 'marks' => array_slice($marks, 0, 4)];
    }
}

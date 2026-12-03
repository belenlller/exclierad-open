<?php

namespace App\Domain\Informes;

/**
 * Categorías de evaluación BI-RADS para ligar a plantillas y a la doble lectura (cédula 125 y 127).
 * Solo los identificadores de categoría con una descripción redactada aquí, no el léxico del atlas
 * del ACR. Las categorías aparecen en la NOM-041-SSA2-2011 (DOF 09/06/2011) y en la regulación de
 * mastografía de EE. UU. (21 CFR 900.12(c)(1)(iv)). Viven en código y no en un seeder para que
 * existan en cualquier instalación sin sembrar nada. El catálogo de códigos ACR no se incluye: su
 * licencia no lo permite; lo carga el cliente con `php artisan informes:cargar-codigos ACR archivo.csv`.
 */
class Birads
{
    public const SOURCE = 'NOM-041-SSA2-2011; 21 CFR 900.12(c)(1)(iv)';

    public const CATEGORIES = [
        '0' => 'Evaluación incompleta, requiere estudios adicionales',
        '1' => 'Negativo',
        '2' => 'Hallazgo benigno',
        '3' => 'Hallazgo probablemente benigno, seguimiento a corto plazo',
        '4' => 'Hallazgo sospechoso de malignidad',
        '4A' => 'Sospecha baja de malignidad',
        '4B' => 'Sospecha intermedia de malignidad',
        '4C' => 'Sospecha moderada a alta de malignidad',
        '5' => 'Altamente sugestivo de malignidad',
        '6' => 'Malignidad confirmada por biopsia',
    ];

    /** @return list<array{code: string, description: string}> */
    public static function search(string $q): array
    {
        $q = mb_strtolower(trim($q));

        return collect(self::CATEGORIES)
            ->map(fn ($d, $c) => ['code' => (string) $c, 'description' => $d])
            ->filter(fn ($r) => $q === '' || str_starts_with(mb_strtolower($r['code']), $q) || str_contains(mb_strtolower($r['description']), $q))
            ->values()->all();
    }
}

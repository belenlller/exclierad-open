<?php

namespace App\Domain\Billing;

/**
 * Regla de "qué ampara" de un cobro con formas de pago (la usan el cobro y su corrección).
 *
 * Las claves son "estudio:servicio" (study_id:study_type_id) de los servicios del cobro.
 *  - Ninguna forma puede amparar un servicio ajeno al cobro.
 *  - En un MIXTO (más de una forma), cada forma ampara al menos un servicio y entre todas
 *    amparan todos. Con una sola forma, "qué ampara" es opcional: ampara todo.
 */
final class TenderCoverRules
{
    /**
     * @param  list<list<string>>  $coversPerTender  claves por forma de pago, en orden
     * @param  list<string>  $validKeys  claves de los servicios del cobro
     * @return string|null mensaje de error, o null si cumple
     */
    public static function check(array $coversPerTender, array $validKeys): ?string
    {
        $valid = array_flip($validKeys);
        $union = [];
        foreach (array_values($coversPerTender) as $i => $keys) {
            foreach ($keys as $key) {
                if (! isset($valid[$key])) {
                    return 'La forma de pago #'.($i + 1).' ampara un servicio que no es de este cobro.';
                }
                $union[$key] = true;
            }
        }

        if (count($coversPerTender) > 1) {
            foreach (array_values($coversPerTender) as $i => $keys) {
                if ($keys === []) {
                    return 'Pago mixto: indica qué ampara cada forma de pago (falta en la forma #'.($i + 1).').';
                }
            }
            if (array_diff($validKeys, array_keys($union)) !== []) {
                return 'Pago mixto: todos los servicios deben quedar amparados por alguna forma de pago.';
            }
        }

        return null;
    }

    /** @return list<string> claves "estudio:servicio" de los costos de unos estudios */
    public static function keysForStudies(iterable $studies): array
    {
        $keys = [];
        foreach ($studies as $study) {
            foreach ($study->costs as $cost) {
                $keys[] = $study->id.':'.$cost->study_type_id;
            }
        }

        return array_values(array_unique($keys));
    }

    /** @return list<string> claves normalizadas (únicas y ordenadas) */
    public static function normalize(?array $keys): array
    {
        $keys = array_values(array_unique(array_map('strval', $keys ?? [])));
        sort($keys);

        return $keys;
    }
}

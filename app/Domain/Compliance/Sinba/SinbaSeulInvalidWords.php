<?php

namespace App\Domain\Compliance\Sinba;

/**
 * Catálogo oficial de "Palabras inválidas en campos de especifique para SEUL"
 * (lista oficial «Palabras Invalidas para SEUL» de la DGIS, 2026-03-23).
 *
 * IMPORTANTE — qué ES y qué NO es este catálogo:
 * El validador SEUL de SINBA rechaza que un campo **"especifique / otro"** de texto libre repita un
 * valor que YA existe como opción del catálogo estructurado. Ej.: si el layout ya ofrece la opción
 * "CONSULTA EXTERNA" para PROCEDENCIA, el campo `especifiqueProcedencia` NO puede volver a escribir
 * "CONSULTA EXTERNA" (ni "CONSULTA", "URGENCIAS", …): eso es dato redundante y SEUL lo invalida.
 *
 * NO es un filtro de nombres de paciente. El anonimizador de NOMBRE/APELLIDO del exportador
 * (`SinbaB002Exporter::sanitizeName`) es una heurística SEPARADA y propia del sistema; no confundir.
 *
 * Alcance de esta transcripción: la sección **"Egresos"** del PDF, que es la que aplica a B002.
 * Son dos campos de especifique:
 *   - `especifiqueProcedencia` → columna B002 `ESPECIFIQUEPROCEDENCIA`.
 *   - `otroMetodo` (método anticonceptivo) → columna B002 `OTROMETODO`.
 * Las secciones "Urgencias" (`especifiqueEspecialidad`) y "Lesiones" del mismo PDF pertenecen a otras
 * guías (B015/lesiones) y quedan fuera del contrato de B002 — no se transcriben aquí a propósito, para
 * no fabricar cobertura que este exportador no emite.
 *
 * Comparación normalizada (mayúsculas, sin acentos, espacios colapsados): SEUL compara sin distinguir
 * mayúsculas ni acentos, así que un valor "Consulta  Externa" también se invalida.
 */
final class SinbaSeulInvalidWords
{
    /**
     * Palabras inválidas por campo de "especifique", transcritas literal del catálogo oficial
     * (sección Egresos). El orden espeja el PDF. No editar sin re-cotejar contra el PDF vigente.
     */
    public const BY_FIELD = [
        // 1. especifiqueProcedencia (13 valores en el catálogo)
        'especifiqueProcedencia' => [
            'CONSULTA EXTERNA', 'CONSULTA', 'URGENCIAS', 'URGENCIA', 'REFERIDO',
            'CUNERO PATOLOGICO', 'CUNEROS PATOLOGICOS', 'CUNERO', 'CUNEROS',
            'OTRO', 'OTROS', 'OTRA', 'OTRAS',
        ],

        // 2. otroMetodo — método anticonceptivo (26 valores en el catálogo)
        'otroMetodo' => [
            'NINGUNO', 'HORMONAL ORAL', 'HORMONAL', 'ORAL',
            'INYECTABLE MENSUAL', 'INYECTABLE BIMESTRAL', 'INYECTABLE',
            'IMPLANTE SUBDERMICO', 'IMPLANTE', 'SUBDERMICO', 'DIU',
            'PRESERVATIVO FEMENINO', 'PRESERVATIVO MASCULINO', 'PRESERVATIVO',
            'DIU MEDICADO', 'PARCHE DERMICO', 'PARCHE', 'DERMICO', 'OTB',
            'OCLUSION TUBARICA BILATERAL', 'OCLUSION', 'OCLUSION TUBARICA',
            'TUBARICA BILATERAL', 'OTRO METODO', 'OTRO', 'METODO',
        ],
    ];

    /**
     * Columna B002 → campo de "especifique" del catálogo. Solo estas columnas del layout son campos
     * de texto libre "especifique / otro"; el resto no aplica a este validador.
     */
    public const COLUMN_FIELD = [
        'ESPECIFIQUEPROCEDENCIA' => 'especifiqueProcedencia',
        'OTROMETODO' => 'otroMetodo',
    ];

    /** Normaliza para comparar como SEUL: mayúsculas, sin acentos, espacios colapsados. */
    public static function normalize(string $value): string
    {
        $upper = mb_strtoupper(trim($value));
        // Quita acentos comunes del español (SEUL compara sin acentos).
        $noAccents = strtr($upper, [
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
        ]);

        return preg_replace('/\s+/', ' ', $noAccents);
    }

    /** ¿El valor es una palabra inválida para ese campo de especifique? */
    public static function isInvalid(string $field, ?string $value): bool
    {
        if ($value === null || trim($value) === '' || ! isset(self::BY_FIELD[$field])) {
            return false;
        }

        $needle = self::normalize($value);
        foreach (self::BY_FIELD[$field] as $bad) {
            if ($needle === self::normalize($bad)) {
                return true;
            }
        }

        return false;
    }

    /** Devuelve el id de campo de especifique para una columna B002, o null si no es campo de especifique. */
    public static function fieldForColumn(string $column): ?string
    {
        return self::COLUMN_FIELD[$column] ?? null;
    }
}

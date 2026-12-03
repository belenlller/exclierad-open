<?php

namespace App\Support;

use App\Models\Branch;

/**
 * Marca de la SEDE para los impresos (PDF de interpretación y carta al médico): parte de la marca de la
 * instancia (Brand, BRAND_*) y la sede pone encima lo suyo cuando lo tiene capturado en Catálogos:
 * logotipo, dirección, teléfono, horario y los datos sanitarios (licencia o aviso COFEPRIS y responsable
 * sanitario con cédulas y especialidad). Los datos sanitarios van en bloque: si la sede tiene los suyos,
 * no se mezclan con los de la marca (sería otro establecimiento). Si no tiene, solo la sede principal
 * (Matriz) usa los de la marca, que son los de su establecimiento; cualquier otra sede sale con el
 * renglón en blanco (BX-17, D-19): un impreso con valor legal no declara la licencia de otra sede.
 * BX-23: rad:sanitarios-desde-marca (migración al desplegar) pasa la marca a la fila de la Matriz;
 * desde ahí la Matriz lee su fila y la marca solo es respaldo mientras la fila siga vacía.
 */
final class BranchBrand
{
    /** Brand::all() con lo de la sede encima. */
    public static function resolve(?Branch $branch): array
    {
        $b = Brand::all();
        $b['sanitary_license_label'] = 'Licencia sanitaria';
        if (! $branch) {
            return $b;
        }

        foreach (['address' => 'address', 'contact_phone' => 'phone', 'schedule' => 'schedule_text'] as $key => $column) {
            if (trim((string) $branch->{$column}) !== '') {
                $b[$key] = trim((string) $branch->{$column});
            }
        }
        if ($url = self::publicUrl($branch->logo_path)) {
            $b['logo_url'] = $url;
        }
        if ($branch->hasOwnSanitaryData()) {
            foreach (array_keys(Branch::SANITARY_FIELDS) as $field) {
                $b[$field] = trim((string) $branch->{$field});
            }
            $b['sanitary_license_label'] = $branch->sanitary_license_kind === 'aviso'
                ? 'Aviso de funcionamiento COFEPRIS' : 'Licencia sanitaria';
        } elseif (! $branch->is_main) {
            // BX-17: sede sin datos propios que no es la Matriz → en blanco, nunca los de la marca.
            foreach (array_keys(Branch::SANITARY_FIELDS) as $field) {
                $b[$field] = '';
            }
        }

        return $b;
    }

    /** Ruta en disco del logotipo para dompdf: el de la sede si existe; si no, el de la marca. */
    public static function logoFile(?Branch $branch): ?string
    {
        $rel = self::safeRelative($branch?->logo_path);

        return $rel !== null && is_file(public_path($rel)) ? public_path($rel) : Brand::logoFile();
    }

    private static function publicUrl(?string $path): ?string
    {
        $rel = self::safeRelative($path);

        return $rel !== null && is_file(public_path($rel)) ? asset($rel) : null;
    }

    /** Solo rutas relativas dentro de public/, sin «..» ni esquemas. */
    private static function safeRelative(?string $path): ?string
    {
        $p = ltrim(trim((string) $path), '/');

        return $p === '' || str_contains($p, '..') || str_contains($p, '://') ? null : $p;
    }
}

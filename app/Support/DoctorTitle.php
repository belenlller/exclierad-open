<?php

namespace App\Support;

/**
 * Saludo a un médico sin repetir el título: si el nombre guardado ya empieza con «Dr.», «Dra.», «Dr(a).»
 * o «Doctor(a)», se usa tal cual; si no, se antepone «Dr(a).». Evita «Dr(a). Dr. …» en la carta al
 * médico y en los correos al médico que envía.
 */
final class DoctorTitle
{
    private const PREFIX = '/^\s*(dr\s*\(a\)|dra|dr|doctora|doctor)\b\.?/iu';

    public static function hasTitle(?string $name): bool
    {
        return $name !== null && preg_match(self::PREFIX, $name) === 1;
    }

    /** «Dr(a). Nombre», o el nombre tal cual si ya trae título. Cadena vacía si no hay nombre. */
    public static function address(?string $name): string
    {
        $name = trim((string) $name);
        if ($name === '') {
            return '';
        }

        return self::hasTitle($name) ? $name : 'Dr(a). '.$name;
    }
}

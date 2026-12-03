<?php

use App\Support\Brand;

if (! function_exists('brand')) {
    /**
     * Marca resuelta (config/brand.php + ajuste `company_name`). Sin argumento devuelve el
     * arreglo completo; con clave, ese valor. Ver App\Support\Brand.
     */
    function brand(?string $key = null, mixed $default = null): mixed
    {
        return Brand::get($key, $default);
    }
}

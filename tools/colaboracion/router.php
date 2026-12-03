<?php

// Router de `php -S` para probar el visor en local (docs/COLABORACION.md). `php -S` sin router pone
// SCRIPT_NAME en /ohif/index.html para /ohif/viewer y Laravel responde 404 (la nota de diseño interna).
// Uso: php -S 127.0.0.1:8765 -t public tools/colaboracion/router.php
$public = dirname(__DIR__, 2).'/public';
$path = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
if ($path !== '/' && is_file($public.$path) && ! str_ends_with($path, '.php')) {
    return false;
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $public.'/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
require $public.'/index.php';

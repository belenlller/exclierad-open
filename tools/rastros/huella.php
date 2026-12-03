<?php

/*
| Huellas para la prueba de rastros de clientes (tests/Support/ClientTraces.php).
|
| Imprime la huella de cada término para pegarla en ClientTraces, sin escribir el término en el repo.
|
|   php tools/rastros/huella.php completo "Nombre Comercial"      término completo (una o varias palabras)
|   php tools/rastros/huella.php prefijo-frase "Centro de Algo"     inicio que puede cruzar palabras
|   php tools/rastros/huella.php prefijo-palabra "Estacio"          inicio de una sola palabra
|   php tools/rastros/huella.php --archivo /ruta/fuera/del/repo.txt líneas «tipo<TAB>término» (# comenta)
|
| En el archivo, las líneas «permitido<TAB>frase» se saltan: son frases públicas que van en claro en
| ClientTraces::PERMITIDOS (titular de los derechos, URL del repositorio), no huellas.
|
| La salida trae solo huellas y longitudes. La lista en claro se guarda fuera del repositorio.
| Requiere `composer install` (usa el autoload de desarrollo).
*/

require __DIR__.'/../../vendor/autoload.php';

use Tests\Support\ClientTraces;

$entradas = [];
if (($argv[1] ?? '') === '--archivo') {
    $ruta = $argv[2] ?? '';
    if (! is_file($ruta)) {
        fwrite(STDERR, "No existe el archivo.\n");
        exit(1);
    }
    foreach (file($ruta, FILE_IGNORE_NEW_LINES) as $linea) {
        if (trim($linea) === '' || str_starts_with(ltrim($linea), '#')) {
            continue;
        }
        [$tipo, $termino] = array_pad(explode("\t", $linea, 2), 2, '');
        if (trim($tipo) === 'permitido') {
            continue;
        }
        $entradas[] = [trim($tipo), $termino];
    }
} elseif (count($argv) >= 3) {
    $entradas[] = [$argv[1], $argv[2]];
} else {
    fwrite(STDERR, "Uso: php tools/rastros/huella.php completo|prefijo-frase|prefijo-palabra \"término\"\n");
    exit(1);
}

$salida = ['completo' => [], 'prefijo-frase' => [], 'prefijo-palabra' => []];
$longitudes = [];
foreach ($entradas as [$tipo, $termino]) {
    if (! isset($salida[$tipo])) {
        fwrite(STDERR, "Tipo desconocido: {$tipo}\n");
        exit(1);
    }
    $normal = ClientTraces::normalize($termino);
    if ($normal === '') {
        continue;
    }
    $salida[$tipo][] = [strlen($normal), ClientTraces::fingerprint($termino)];
    if ($tipo === 'completo') {
        $longitudes[strlen($normal)] = true;
    }
}

echo "// COMPLETOS\n";
foreach ($salida['completo'] as [, $h]) {
    echo "        '{$h}' => true,\n";
}
foreach (['prefijo-frase' => 'PREFIJOS_FRASE', 'prefijo-palabra' => 'PREFIJOS_PALABRA'] as $tipo => $nombre) {
    echo "// {$nombre}\n";
    $porLargo = [];
    foreach ($salida[$tipo] as [$l, $h]) {
        $porLargo[$l][] = $h;
    }
    ksort($porLargo);
    foreach ($porLargo as $l => $hs) {
        echo "        {$l} => [".implode(', ', array_map(fn ($h) => "'{$h}' => true", $hs))."],\n";
    }
}
ksort($longitudes);
echo "// LONGITUDES\n        ".implode(', ', array_map(fn ($l) => "{$l} => true", array_keys($longitudes))).",\n";

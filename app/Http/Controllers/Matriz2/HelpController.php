<?php

namespace App\Http\Controllers\Matriz2;

use App\Http\Controllers\Controller;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Ayuda en línea (matriz 2, renglón 43): el manual de usuario del RIS completo dentro del sistema. Los capítulos
 * son Markdown en resources/manual/ris (uno por archivo, en orden de nombre, con `titulo` y `rutas` en la
 * cabecera). Se convierten a HTML en el servidor sin dejar pasar HTML propio ni enlaces inseguros.
 */
class HelpController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Matriz2/Ayuda', ['chapters' => self::chapters()]);
    }

    /** @return list<array{slug: string, title: string, routes: list<string>, html: string, text: string}> */
    public static function chapters(): array
    {
        $files = glob(resource_path('manual/ris/*.md')) ?: [];
        sort($files);

        return array_values(array_map(function (string $file) {
            $raw = (string) file_get_contents($file);
            $meta = [];
            if (preg_match('/^---\n(.*?)\n---\n/s', $raw, $m)) {
                foreach (explode("\n", $m[1]) as $line) {
                    [$k, $v] = array_pad(explode(':', $line, 2), 2, '');
                    $meta[trim($k)] = trim($v);
                }
                $raw = substr($raw, strlen($m[0]));
            }
            $slug = preg_replace('/^\d+-/', '', basename($file, '.md'));

            return [
                'slug' => $slug,
                'title' => $meta['titulo'] ?? $slug,
                'routes' => array_values(array_filter(preg_split('/\s+/', $meta['rutas'] ?? '') ?: [])),
                'html' => (string) Str::markdown($raw, ['html_input' => 'escape', 'allow_unsafe_links' => false]),
                'text' => trim(preg_replace('/[#*`>_-]+/', ' ', $raw)),
            ];
        }, $files));
    }
}

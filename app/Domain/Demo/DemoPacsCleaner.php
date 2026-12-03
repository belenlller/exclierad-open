<?php

declare(strict_types=1);

namespace App\Domain\Demo;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Retira del PACS del demo (Orthanc) lo que no es de la colección sembrada: estudios que llegaron por el nodo DICOM
 * del demo, series que guardó el visor (GSPS, KO, capturas) y objetos no DICOM. Lo protegido es el inventario que se
 * tomó al capturar la foto base: los ID de Orthanc de estudios, series e instancias (Orthanc los deriva de los UID,
 * así que no cambian si la colección se vuelve a cargar).
 *
 * Usa un usuario de Orthanc propio (`demo.restablecer.pacs.user`), distinto del de lectura de la app
 * (PACS_ORTHANC_USER) y del de escritura del visor (PACS_ORTHANC_WRITE_USER); en el Orthanc del demo un filtro Lua le
 * deja solo GET y DELETE (la nota de diseño interna). Antes de borrar nada revisa que el Orthanc sea el del demo, con
 * tres guardas: su nombre (`Name` de /system) es el de DEMO_PACS_NOMBRE y el de la foto; tiene al menos el 90 % de
 * lo protegido; y lo que sobra no pasa de `demo.restablecer.pacs.max_estudios`. La primera es la que distingue otro
 * PACS que también tenga la colección pública (el de pruebas o el de la red de demostración): con las otras dos
 * solas, ese PACS pasaba y se habría borrado todo lo demás que guarda.
 */
final class DemoPacsCleaner
{
    /** Fracción mínima de las instancias protegidas que debe estar en el Orthanc para aceptar que es el del demo. */
    public const MIN_PRESENT = 0.9;

    public static function configured(): bool
    {
        $c = (array) config('demo.restablecer.pacs', []);

        return trim((string) ($c['url'] ?? '')) !== '' && trim((string) ($c['user'] ?? '')) !== '' && (string) ($c['password'] ?? '') !== '';
    }

    /** Por qué no se puede usar el usuario de limpieza, o null si está bien. */
    public static function credentialProblem(): ?string
    {
        if (! self::configured()) {
            return 'Sin URL, usuario o contraseña de limpieza del PACS del demo (DEMO_PACS_URL, DEMO_PACS_LIMPIEZA_USER y DEMO_PACS_LIMPIEZA_PASSWORD).';
        }
        if (trim((string) config('demo.restablecer.pacs.nombre', '')) === '') {
            return 'Falta DEMO_PACS_NOMBRE: el nombre (Name) del Orthanc del demo, para no confundirlo con otro PACS que tenga la misma colección.';
        }
        $user = (string) config('demo.restablecer.pacs.user');
        foreach (['services.pacs.user' => 'el de lectura de la app (PACS_ORTHANC_USER)', 'viewer.pacs_write.user' => 'el de escritura del visor (PACS_ORTHANC_WRITE_USER)'] as $key => $what) {
            if ($user !== '' && $user === (string) config($key)) {
                return "El usuario de limpieza del PACS es el mismo que {$what}: usa uno propio, con permiso de borrado.";
            }
        }

        return null;
    }

    /**
     * Inventario actual: estudios con su UID y series, y series con sus instancias.
     *
     * @return array{studies: array<string, array{uid: string, series: list<string>}>, series: array<string, list<string>>}
     */
    public function inventory(): array
    {
        $studies = [];
        foreach ((array) $this->get('/studies?expand') as $s) {
            $studies[(string) $s['ID']] = ['uid' => (string) ($s['MainDicomTags']['StudyInstanceUID'] ?? ''), 'series' => array_values(array_map('strval', (array) ($s['Series'] ?? [])))];
        }
        $series = [];
        foreach ((array) $this->get('/series?expand') as $s) {
            $series[(string) $s['ID']] = array_values(array_map('strval', (array) ($s['Instances'] ?? [])));
        }

        return ['studies' => $studies, 'series' => $series];
    }

    /** Nombre del Orthanc (`Name` de /system); se niega si no es el de DEMO_PACS_NOMBRE. */
    public function assertIdentity(?string $fromSnapshot = null): string
    {
        $name = (string) (((array) $this->get('/system'))['Name'] ?? '');
        $expected = trim((string) config('demo.restablecer.pacs.nombre', ''));
        if ($expected === '' || $name !== $expected) {
            throw new RuntimeException("El PACS configurado se llama «{$name}» y el del demo es «{$expected}»: no se toca.");
        }
        if ($fromSnapshot !== null && $fromSnapshot !== $name) {
            throw new RuntimeException("La foto base se tomó del PACS «{$fromSnapshot}» y el configurado es «{$name}»: vuelve a capturar.");
        }

        return $name;
    }

    /** Lo protegido para el manifiesto de la foto: ID de estudios, series e instancias, y los UID de los estudios. */
    public function protectedFromCurrent(): array
    {
        $name = $this->assertIdentity();
        $inv = $this->inventory();

        return [
            'name' => $name,
            'studies' => array_keys($inv['studies']),
            'study_uids' => array_values(array_filter(array_column($inv['studies'], 'uid'))),
            'series' => array_keys($inv['series']),
            'instances' => array_values(array_merge(...array_values($inv['series']) ?: [[]])),
        ];
    }

    /**
     * Qué se borraría (o se borra, con $apply) para dejar solo lo protegido.
     *
     * @param  array{studies: list<string>, series: list<string>, instances: list<string>}  $protected
     * @return array{studies: list<string>, series: list<string>, instances: list<string>, present: float}
     */
    public function clean(array $protected, bool $apply): array
    {
        $pStudies = array_flip((array) ($protected['studies'] ?? []));
        $pSeries = array_flip((array) ($protected['series'] ?? []));
        $pInstances = array_flip((array) ($protected['instances'] ?? []));
        if ($pStudies === [] || $pInstances === []) {
            throw new RuntimeException('La foto base no tiene inventario del PACS: no se borra nada del PACS (vuelve a capturar con el PACS del demo configurado).');
        }
        $this->assertIdentity(isset($protected['name']) ? (string) $protected['name'] : null);
        $inv = $this->inventory();

        $present = 0;
        foreach ($inv['series'] as $instances) {
            foreach ($instances as $i) {
                $present += isset($pInstances[$i]) ? 1 : 0;
            }
        }
        $fraction = $present / count($pInstances);
        if ($fraction < self::MIN_PRESENT) {
            throw new RuntimeException(sprintf('El PACS configurado no parece el del demo: solo tiene %.0f %% de la colección protegida. No se borra nada.', $fraction * 100));
        }

        $plan = ['studies' => [], 'series' => [], 'instances' => [], 'present' => $fraction];
        foreach ($inv['studies'] as $id => $study) {
            if (! isset($pStudies[$id])) {
                $plan['studies'][] = $id;

                continue;
            }
            foreach ($study['series'] as $sid) {
                if (! isset($pSeries[$sid])) {
                    $plan['series'][] = $sid;

                    continue;
                }
                foreach ($inv['series'][$sid] ?? [] as $iid) {
                    if (! isset($pInstances[$iid])) {
                        $plan['instances'][] = $iid;
                    }
                }
            }
        }
        $max = max(0, (int) config('demo.restablecer.pacs.max_estudios', 500));
        if (count($plan['studies']) > $max) {
            throw new RuntimeException('Habría que retirar '.count($plan['studies'])." estudios del PACS (tope {$max} por limpieza): no parece el PACS del demo. No se borra nada.");
        }
        if ($apply) {
            foreach (['studies', 'series', 'instances'] as $level) {
                foreach ($plan[$level] as $id) {
                    $this->delete("/{$level}/{$id}");
                }
            }
        }

        return $plan;
    }

    private function client(): PendingRequest
    {
        return Http::withBasicAuth((string) config('demo.restablecer.pacs.user'), (string) config('demo.restablecer.pacs.password'))
            ->acceptJson()->timeout(60);
    }

    private function url(string $path): string
    {
        return rtrim((string) config('demo.restablecer.pacs.url'), '/').$path;
    }

    private function get(string $path): mixed
    {
        $resp = $this->client()->get($this->url($path));
        if (! $resp->successful()) {
            throw new RuntimeException("El PACS del demo respondió {$resp->status()} a GET {$path}.");
        }

        return $resp->json();
    }

    private function delete(string $path): void
    {
        if (preg_match('#^/(studies|series|instances)/[0-9a-f-]{20,64}$#', $path) !== 1) {
            throw new RuntimeException("Ruta de borrado inesperada: {$path}");
        }
        $resp = $this->client()->delete($this->url($path));
        if (! $resp->successful() && $resp->status() !== 404) {
            throw new RuntimeException("El PACS del demo respondió {$resp->status()} a DELETE {$path}.");
        }
    }
}

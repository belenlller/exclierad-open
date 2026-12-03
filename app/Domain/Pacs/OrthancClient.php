<?php

namespace App\Domain\Pacs;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Cliente de SOLO LECTURA de la API REST de Orthanc (127.0.0.1:8042). Únicamente hace GET: el usuario de
 * la app (`app`) no puede escribir y este código tampoco lo intenta. Las credenciales salen de
 * `services.pacs` (.env del servidor) y nunca viajan al navegador.
 */
class OrthancClient
{
    public function configured(): bool
    {
        return PacsEndpoint::configured(); // credenciales + solo loopback o TLS
    }

    /**
     * Cambios desde `$since` (cursor). Orthanc numera los cambios con `Seq`; `Last` es el último.
     *
     * @return array{changes: list<array{ChangeType: string, ID: string, ResourceType: string, Seq: int}>, last: int, done: bool}
     */
    public function changes(int $since, int $limit): array
    {
        $body = $this->get('/changes', ['since' => $since, 'limit' => $limit]);

        return [
            'changes' => array_values(array_filter($body['Changes'] ?? [], 'is_array')),
            'last' => (int) ($body['Last'] ?? $since),
            'done' => (bool) ($body['Done'] ?? true),
        ];
    }

    /** Número del último cambio registrado en Orthanc. */
    public function lastSeq(): int
    {
        return (int) ($this->get('/changes', ['last' => ''])['Last'] ?? 0);
    }

    /**
     * Huella del índice de Orthanc: el primer cambio de su registro (ID + fecha). Si cambia, el índice se
     * rehízo (otra base o reindexado) y los números de cambio volvieron a empezar.
     */
    public function changesOrigin(): ?string
    {
        $first = $this->changes(0, 1)['changes'][0] ?? null;

        return $first ? ($first['ID'] ?? '').'|'.($first['Date'] ?? '') : null;
    }

    /** @return list<string> IDs de estudio de Orthanc, paginados */
    public function studyIds(int $since, int $limit): array
    {
        $ids = $this->get('/studies', ['since' => $since, 'limit' => $limit]);

        return array_values(array_filter($ids, 'is_string'));
    }

    /** Estudio con sus series, listo para emparejar; null si Orthanc ya no lo tiene. */
    public function fetchStudy(string $orthancId): ?DicomStudyData
    {
        $this->assertId($orthancId);
        $study = $this->get("/studies/{$orthancId}", [], allowMissing: true);
        if ($study === null) {
            return null;
        }
        $series = array_values(array_filter($this->get("/studies/{$orthancId}/series", [], allowMissing: true) ?? [], 'is_array'));
        [$tags, $aet] = $this->deviceOf(DicomStudyData::mainSeries($series));

        return DicomStudyData::fromOrthanc($study, $series, $tags, $aet);
    }

    /**
     * Equipo de la serie principal: las etiquetas de una de sus instancias (modelo y número de serie no son
     * etiquetas principales del índice) y el AE de origen. Opcional: si falla, el estudio se empareja igual
     * y, sin código de sede, va a revisión.
     *
     * @return array{0: ?array, 1: ?string}
     */
    private function deviceOf(?array $series): array
    {
        $instance = (string) (array_values($series['Instances'] ?? [])[0] ?? '');
        if ($instance === '' || ! preg_match('/^[0-9a-f]{8}(-[0-9a-f]{8}){4}$/', $instance)) {
            return [null, null];
        }
        try {
            $tags = $this->get("/instances/{$instance}/simplified-tags", [], allowMissing: true);
            $resp = $this->http()->get($this->url("/instances/{$instance}/metadata/RemoteAET"));
            $aet = $resp->successful() ? trim($resp->body()) : null;
        } catch (RuntimeException|\Illuminate\Http\Client\ConnectionException) {
            return [null, null];
        }

        return [$tags, $aet !== '' ? $aet : null];
    }

    /**
     * Miniatura JPEG de un estudio: la instancia de en medio de la serie de imagen de en medio (evita
     * localizadores y reportes). `/rendered?width=` reescala en Orthanc; `/preview` daría la placa completa.
     */
    public function thumbnail(string $orthancStudyId, int $width = 320): ?string
    {
        $this->assertId($orthancStudyId);
        $series = $this->get("/studies/{$orthancStudyId}/series", [], allowMissing: true) ?? [];
        $images = array_values(array_filter($series, fn ($s) => is_array($s) && ! empty($s['Instances'])
            && ! in_array(strtoupper((string) ($s['MainDicomTags']['Modality'] ?? '')), DicomModalities::NON_IMAGE, true)));
        if ($images === []) {
            return null;
        }
        usort($images, fn ($a, $b) => (int) ($a['MainDicomTags']['SeriesNumber'] ?? 0) <=> (int) ($b['MainDicomTags']['SeriesNumber'] ?? 0));
        $pick = $images[intdiv(count($images), 2)];
        $instances = array_values($pick['Instances']);
        $instance = (string) $instances[intdiv(count($instances), 2)];
        $this->assertId($instance);

        $resp = $this->http()->accept('image/jpeg')->timeout(20)
            ->get($this->url("/instances/{$instance}/rendered"), ['width' => $width, 'height' => $width, 'smooth' => 1]);

        return $resp->successful() && str_starts_with((string) $resp->header('Content-Type'), 'image/') ? $resp->body() : null;
    }

    /**
     * Matriz 2, renglones 47 y 48: una muestra de etiquetas por serie (la primera instancia; de las series SR,
     * cada una) para documentar la adquisición. Solo GET, como todo este cliente.
     *
     * @return list<array{modality: string, tags: array}>
     */
    public function seriesSamples(string $orthancStudyId): array
    {
        $this->assertId($orthancStudyId);
        $out = [];
        foreach ($this->get("/studies/{$orthancStudyId}/series", [], allowMissing: true) ?? [] as $series) {
            if (! is_array($series)) {
                continue;
            }
            $modality = strtoupper((string) ($series['MainDicomTags']['Modality'] ?? ''));
            $instances = array_values($series['Instances'] ?? []);
            foreach (array_slice($instances, 0, $modality === 'SR' ? 5 : 1) as $instance) {
                if (! is_string($instance) || ! preg_match('/^[0-9a-f]{8}(-[0-9a-f]{8}){4}$/', $instance)) {
                    continue;
                }
                $tags = $this->get("/instances/{$instance}/simplified-tags", [], allowMissing: true);
                if (is_array($tags)) {
                    $out[] = ['modality' => $modality, 'tags' => $tags + ['SeriesDescription' => $series['MainDicomTags']['SeriesDescription'] ?? null]];
                }
            }
        }

        return $out;
    }

    private function get(string $path, array $query = [], bool $allowMissing = false): ?array
    {
        $resp = $this->http()->acceptJson()->get($this->url($path), $query);
        if ($allowMissing && $resp->status() === 404) {
            return null;
        }
        if (! $resp->successful()) {
            throw new RuntimeException("Orthanc respondió {$resp->status()} en {$path}");
        }
        $json = $resp->json();

        return is_array($json) ? $json : [];
    }

    private function http(): PendingRequest
    {
        if (! $this->configured()) {
            throw new RuntimeException('El PACS no está configurado (PACS_ORTHANC_PASSWORD) o su URL no es de la misma máquina ni TLS.');
        }

        return Http::withBasicAuth((string) config('services.pacs.user'), (string) config('services.pacs.password'))
            ->timeout(30)->connectTimeout(5);
    }

    private function url(string $path): string
    {
        return rtrim((string) config('services.pacs.base_url'), '/').$path;
    }

    /** Los IDs de Orthanc son hashes con guiones: nada más entra en la ruta. */
    private function assertId(string $id): void
    {
        if (! preg_match('/^[0-9a-f]{8}(-[0-9a-f]{8}){4}$/', $id)) {
            throw new RuntimeException('ID de Orthanc inválido.');
        }
    }
}

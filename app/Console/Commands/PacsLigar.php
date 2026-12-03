<?php

namespace App\Console\Commands;

use App\Domain\Pacs\OrthancClient;
use App\Domain\Pacs\PacsLinker;
use App\Models\PacsStudy;
use App\Models\Setting;
use Illuminate\Console\Command;
use Throwable;

/**
 * Liga los estudios del PACS (Orthanc) con los estudios de la app. Pensado para correr cada pocos minutos
 * (docs/PACS_LIGADO.md): lee el registro de cambios de Orthanc desde el último cursor, empareja cada estudio
 * estable nuevo o cambiado y reintenta lo pendiente de los últimos días. Idempotente.
 *
 * Solo lee de Orthanc (el usuario de la app es de solo lectura). La salida son conteos, sin datos de
 * pacientes.
 */
class PacsLigar extends Command
{
    /** Cursor: el último `Seq` del registro de cambios de Orthanc ya procesado. */
    public const CURSOR_KEY = 'pacs_changes_seq';

    /** Huella del índice al que pertenece el cursor (primer cambio del registro). */
    public const ORIGIN_KEY = 'pacs_changes_origin';

    protected $signature = 'rad:pacs-ligar
        {--todo : Recorre TODOS los estudios de Orthanc (primera carga o tras cambiar las reglas), no solo los cambios}
        {--max=20000 : Máximo de cambios de Orthanc que se leen en esta corrida}
        {--lote=1000 : Cambios o estudios por página}
        {--dias=14 : Días hacia atrás para reintentar lo que quedó por revisar o sin coincidencia}';

    protected $description = 'Liga los estudios del PACS (Orthanc) con los estudios de la app: número de expediente, nombre y fechas; lo dudoso va a la bandeja de revisión';

    /** @var array<string, int> */
    private array $counts = [];

    public function handle(OrthancClient $orthanc, PacsLinker $linker): int
    {
        if (! $orthanc->configured()) {
            $this->warn('PACS sin configurar (PACS_ORTHANC_PASSWORD): no se hizo nada.');

            return self::SUCCESS;
        }

        $batch = max(1, min(5000, (int) $this->option('lote')));
        $max = max(1, (int) $this->option('max'));

        try {
            $this->option('todo')
                ? $this->fullScan($orthanc, $linker, $batch)
                : $this->followChanges($orthanc, $linker, $batch, $max);

            foreach ($linker->retryPending(max(0, (int) $this->option('dias'))) as $state => $n) {
                $this->counts['reintento_'.$state] = ($this->counts['reintento_'.$state] ?? 0) + $n;
            }
        } catch (Throwable $e) {
            // Sin datos de pacientes en el mensaje: solo la ruta y el código de Orthanc o el error de red.
            $this->error('Orthanc no respondió: '.$e->getMessage());
            $this->report();

            return self::FAILURE;
        }

        $this->report();

        return self::SUCCESS;
    }

    private function followChanges(OrthancClient $orthanc, PacsLinker $linker, int $batch, int $max): void
    {
        $cursor = (int) Setting::get(self::CURSOR_KEY, 0);
        $last = $orthanc->lastSeq();
        $origin = $orthanc->changesOrigin();
        $knownOrigin = Setting::get(self::ORIGIN_KEY);
        if ($cursor > 0 && ($last < $cursor || ($knownOrigin !== null && $origin !== null && $origin !== $knownOrigin))) {
            // Orthanc empezó de cero (índice nuevo o reindexado): los IDs de estudio son estables, así que
            // repetir todo solo actualiza lo que ya está.
            $this->warn('El registro de cambios de Orthanc volvió a empezar (índice nuevo): se relee desde el inicio.');
            $cursor = 0;
        }
        if ($origin !== null) {
            Setting::set(self::ORIGIN_KEY, $origin);
        }

        $read = 0;
        do {
            $page = $orthanc->changes($cursor, $batch);
            $ids = [];
            foreach ($page['changes'] as $change) {
                if (($change['ChangeType'] ?? '') === 'StableStudy' && is_string($change['ID'] ?? null)) {
                    $ids[$change['ID']] = true;
                }
            }
            foreach (array_keys($ids) as $id) {
                $this->syncOne($orthanc, $linker, $id);
            }
            $read += count($page['changes']);
            $cursor = $page['last'];
            Setting::set(self::CURSOR_KEY, $cursor);
        } while (! $page['done'] && $page['changes'] !== [] && $read < $max);

        $this->counts['cambios_leidos'] = $read;
        $this->counts['cursor'] = $cursor;
    }

    private function fullScan(OrthancClient $orthanc, PacsLinker $linker, int $batch): void
    {
        // Los cambios que lleguen durante el recorrido se leen en la siguiente corrida normal.
        $startSeq = $orthanc->lastSeq();
        $since = 0;
        do {
            $ids = $orthanc->studyIds($since, $batch);
            foreach ($ids as $id) {
                $this->syncOne($orthanc, $linker, $id);
            }
            $since += count($ids);
        } while (count($ids) === $batch);

        Setting::set(self::CURSOR_KEY, $startSeq);
        if ($origin = $orthanc->changesOrigin()) {
            Setting::set(self::ORIGIN_KEY, $origin);
        }
        $this->counts['estudios_recorridos'] = $since;
    }

    private function syncOne(OrthancClient $orthanc, PacsLinker $linker, string $orthancId): void
    {
        $data = $orthanc->fetchStudy($orthancId);
        if ($data === null) {
            $this->counts['no_disponible'] = ($this->counts['no_disponible'] ?? 0) + 1;

            return;
        }
        $pacs = $linker->sync($data);
        $key = $pacs->state.($pacs->state === PacsStudy::LINKED ? '_'.$pacs->matched_by : '');
        $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;
    }

    private function report(): void
    {
        ksort($this->counts);
        $this->line(collect($this->counts)->map(fn ($n, $k) => "{$k}={$n}")->implode(' ') ?: 'sin cambios');
    }
}

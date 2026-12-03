<?php

namespace App\Console\Commands\Dicom;

use App\Domain\Pacs\Worklist\WorklistPublisher;
use Illuminate\Console\Command;

/**
 * Repaso de la Modality Worklist: publica lo que falte (por ejemplo tras encenderla o tras un error de
 * escritura), reescribe lo que cambió y retira lo vencido. Idempotente; la salida son conteos.
 */
class MwlSync extends Command
{
    protected $signature = 'rad:mwl-sync';

    protected $description = 'Pone al día los archivos de la Modality Worklist DICOM con los estudios admitidos';

    public function handle(WorklistPublisher $publisher): int
    {
        if (! $publisher->enabled()) {
            $this->warn('Worklist DICOM apagada (DICOM_MWL_ENABLED=false): no se hizo nada.');

            return self::SUCCESS;
        }
        $counts = $publisher->syncAll();
        $this->line(collect($counts)->map(fn ($v, $k) => "{$k}={$v}")->implode(' '));

        return self::SUCCESS;
    }
}

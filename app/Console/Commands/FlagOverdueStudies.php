<?php

namespace App\Console\Commands;

use App\Enums\StudyStatus;
use App\Models\Study;
use App\Support\BusinessDays;
use App\Support\Hemodialysis;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Marca como RETRASO los estudios APROBADOS (firmados) que llevan más de 3 DÍAS HÁBILES sin entregarse.
 * Días hábiles = excluye sábados, domingos y feriados oficiales de México (ver BusinessDays).
 * Se corre a diario (ver routes/console.php). Idempotente.
 */
class FlagOverdueStudies extends Command
{
    protected $signature = 'studies:flag-overdue {--days=3}';

    protected $description = 'Marca estudios aprobados sin entregar > N días hábiles como Retraso';

    public function handle(): int
    {
        $limit = (int) $this->option('days');
        $today = Carbon::today();
        $flagged = 0;

        Study::where('status', StudyStatus::APROBADO)
            // Lo creado antes de la fecha de arranque no se marca en retraso: no es trabajo en curso (BX-21).
            ->trabajoVivo()
            // Hemodiálisis: una sesión cerrada no se «entrega»; nunca se marca en retraso.
            ->when(Hemodialysis::enabled(), fn ($q) => $q->whereNot(fn ($s) => $s->dialysisSessions()))
            ->with(['interpretations' => fn ($q) => $q->where('status', 11), 'biopsyProcedure.currentCorrelation'])
            ->chunkById(500, function ($studies) use ($limit, $today, &$flagged) {
                foreach ($studies as $study) {
                    // Biopsias: en un estudio intervencionista la aprobación es la correlación firmada.
                    $approvedAt = $study->biopsyProcedure?->currentCorrelation?->signed_at
                        ?? $study->interpretations->max('approved_at');
                    if (! $approvedAt) {
                        continue;
                    }
                    if (BusinessDays::between(Carbon::parse($approvedAt), $today) > $limit) {
                        $study->update(['status' => StudyStatus::RETRASO]);
                        $flagged++;
                    }
                }
            });

        $this->info("Estudios marcados como Retraso: {$flagged}");

        return self::SUCCESS;
    }
}

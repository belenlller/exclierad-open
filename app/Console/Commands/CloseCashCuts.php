<?php

namespace App\Console\Commands;

use App\Domain\Reports\CashCutService;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Cierre AUTOMÁTICO de los cortes de caja (23:59, ver routes/console.php y /tasks/close-cash-cuts).
 * Cierra el corte de cada cajero que cobró en la fecha. Idempotente: un corte ya cerrado no se toca.
 *
 * Sin --date cierra HOY y recupera los 7 días anteriores que hayan quedado abiertos (si un disparo
 * de las 23:59 falló, el siguiente lo pone al día).
 */
class CloseCashCuts extends Command
{
    protected $signature = 'caja:cerrar-cortes {--date= : Fecha de cobro Y-m-d (solo ese día)}';

    protected $description = 'Cierra automáticamente los cortes de caja del día (idempotente)';

    private const CATCH_UP_DAYS = 7;

    public function handle(CashCutService $cuts): int
    {
        if ($date = $this->option('date')) {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $this->error('Fecha inválida; usa Y-m-d.');

                return self::FAILURE;
            }
            $dates = [$date];
        } else {
            $today = Carbon::today();
            $dates = [];
            for ($i = self::CATCH_UP_DAYS; $i >= 0; $i--) {
                $dates[] = $today->copy()->subDays($i)->toDateString();
            }
        }

        $closed = 0;
        $already = 0;
        foreach ($dates as $d) {
            $r = $cuts->closeAllForDate($d);
            $closed += $r['closed'];
            $already += $r['already'];
        }

        $this->info("Cortes cerrados: {$closed} · ya estaban cerrados: {$already}");

        return self::SUCCESS;
    }
}

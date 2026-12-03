<?php

namespace App\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Cálculo de días hábiles en México: excluye sábados, domingos y los días de descanso obligatorio
 * de la Ley Federal del Trabajo (art. 74). Usado por el job de "Retraso" (3 días hábiles sin entregar).
 */
class BusinessDays
{
    /** Días feriados oficiales (descanso obligatorio) de México para un año dado. */
    public static function holidaysMx(int $year): array
    {
        return [
            Carbon::create($year, 1, 1),                          // Año Nuevo
            self::nthWeekdayOfMonth($year, 2, CarbonInterface::MONDAY, 1),  // 1er lunes de feb (Constitución)
            self::nthWeekdayOfMonth($year, 3, CarbonInterface::MONDAY, 3),  // 3er lunes de mar (Benito Juárez)
            Carbon::create($year, 5, 1),                          // Día del Trabajo
            Carbon::create($year, 9, 16),                         // Independencia
            self::nthWeekdayOfMonth($year, 11, CarbonInterface::MONDAY, 3), // 3er lunes de nov (Revolución)
            Carbon::create($year, 12, 25),                        // Navidad
        ];
    }

    private static function nthWeekdayOfMonth(int $year, int $month, int $weekday, int $n): Carbon
    {
        $date = Carbon::create($year, $month, 1);
        $count = 0;
        while (true) {
            if ($date->dayOfWeek === $weekday) {
                $count++;
                if ($count === $n) {
                    return $date->copy();
                }
            }
            $date->addDay();
        }
    }

    public static function isHoliday(Carbon $date): bool
    {
        foreach (self::holidaysMx($date->year) as $h) {
            if ($date->isSameDay($h)) {
                return true;
            }
        }
        return false;
    }

    public static function isBusinessDay(Carbon $date): bool
    {
        return ! $date->isWeekend() && ! self::isHoliday($date);
    }

    /** Cuenta días hábiles transcurridos entre $from y $to (excluye el día inicial, incluye el final). */
    public static function between(Carbon $from, Carbon $to): int
    {
        $count = 0;
        $cursor = $from->copy()->startOfDay();
        $end = $to->copy()->startOfDay();
        while ($cursor->lt($end)) {
            $cursor->addDay();
            if (self::isBusinessDay($cursor)) {
                $count++;
            }
        }
        return $count;
    }
}

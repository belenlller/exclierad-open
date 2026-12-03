<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Filtro «desde el día X / hasta el día Y» sobre una columna de fecha y hora que el motor puede resolver
 * con un índice. Da el mismo resultado que `whereDate(col, '>=', X)` / `whereDate(col, '<=', Y)`, pero
 * sin envolver la columna en DATE(), que en MySQL impide usar el índice:
 *
 *   DATE(col) >= X   ⇔  col >= 'X'          (MySQL lo toma como X 00:00:00; en SQLite 'X …' >= 'X')
 *   DATE(col) <= Y   ⇔  col <  'Y + 1 día'  (en SQLite '… 23:59:59' < 'Y+1' y 'Y+1 00:00:00' no)
 *
 * Solo se usa la forma por rango con un día bien formado (AAAA-MM-DD o un Carbon); cualquier otro valor
 * (vacío, nulo, con hora, fecha imposible, otro tipo) sigue por whereDate, exactamente como antes.
 */
final class DayRange
{
    public static function from(Builder $query, string $column, mixed $day): Builder
    {
        $ymd = $day === null ? null : self::ymd($day);

        return $ymd === null
            ? $query->whereDate($column, '>=', $day)
            : $query->where($column, '>=', $ymd);
    }

    public static function until(Builder $query, string $column, mixed $day): Builder
    {
        $ymd = $day === null ? null : self::ymd($day);
        $next = $ymd === null ? null : \Carbon\Carbon::createFromFormat('!Y-m-d', $ymd)->addDay()->format('Y-m-d');

        // 9999-12-31 + 1 día ya no mide 10 caracteres y como texto compara mal: se deja a whereDate.
        return $next === null || strlen($next) !== 10
            ? $query->whereDate($column, '<=', $day)
            : $query->where($column, '<', $next);
    }

    /** Del día $from al día $to, ambos incluidos (equivale a los dos whereDate juntos). */
    public static function between(Builder $query, string $column, mixed $from, mixed $to): Builder
    {
        return self::until(self::from($query, $column, $from), $column, $to);
    }

    /** Un solo día (equivale a `whereDate(col, $day)`). */
    public static function on(Builder $query, string $column, mixed $day): Builder
    {
        return self::until(self::from($query, $column, $day), $column, $day);
    }

    private static function ymd(mixed $day): ?string
    {
        if ($day instanceof CarbonInterface) {
            return $day->format('Y-m-d');
        }
        // Un arreglo u otro tipo (URL armada a mano) sigue por whereDate, como antes; nunca un TypeError.
        if (! is_string($day) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1) {
            return null;
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        // Fecha imposible (2026-02-31): se deja a whereDate, como antes.
        return $parsed !== false && $parsed->format('Y-m-d') === $day ? $day : null;
    }
}

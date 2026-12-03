<?php

namespace App\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Hemodiálisis: bandera de instancia (config/features.php) y reglas de operación del centro
 * (config/hemodialisis.php). Fuente única para rutas, menú, expediente, pruebas y seeders.
 */
class Hemodialysis
{
    /** Días de la semana ISO (1 = lunes … 7 = domingo) con su abreviatura («Mi» distingue al miércoles). */
    public const WEEKDAYS = [1 => 'L', 2 => 'M', 3 => 'Mi', 4 => 'J', 5 => 'V', 6 => 'S', 7 => 'D'];

    public const WEEKDAY_NAMES = [1 => 'lunes', 2 => 'martes', 3 => 'miércoles', 4 => 'jueves', 5 => 'viernes', 6 => 'sábado', 7 => 'domingo'];

    /** ¿Esta instalación es un centro de hemodiálisis? */
    public static function enabled(): bool
    {
        return (bool) config('features.hemodialisis', false);
    }

    /** Turnos configurados: [número => ['inicio' => 'HH:MM', 'fin' => 'HH:MM']]. */
    public static function shifts(): array
    {
        return config('hemodialisis.turnos', []);
    }

    /** Turnos para la pantalla: [['number', 'label', 'start', 'end']]. */
    public static function shiftsForUi(): array
    {
        return collect(self::shifts())->map(fn ($s, $n) => [
            'number' => (int) $n,
            'label' => "Turno {$n}",
            'start' => $s['inicio'],
            'end' => $s['fin'],
        ])->values()->all();
    }

    public static function shiftLabel(?int $shift): string
    {
        if (! $shift || ! isset(self::shifts()[$shift])) {
            return '—';
        }
        $s = self::shifts()[$shift];

        return "Turno {$shift} ({$s['inicio']}–{$s['fin']})";
    }

    /**
     * Turno al que corresponde una hora (sesiones importadas, que no traen turno): el que la contiene o, si
     * cae fuera de todos, el de inicio más cercano. Medianoche exacta = sin hora capturada → null.
     */
    public static function shiftAt(?CarbonInterface $moment): ?int
    {
        if (! $moment || $moment->format('H:i:s') === '00:00:00' || self::shifts() === []) {
            return null;
        }
        $minutes = fn (string $hhmm) => ((int) substr($hhmm, 0, 2)) * 60 + (int) substr($hhmm, 3, 2);
        $at = $moment->hour * 60 + $moment->minute;
        $best = null;
        $bestDistance = PHP_INT_MAX;
        foreach (self::shifts() as $n => $s) {
            $start = $minutes($s['inicio']);
            $end = $minutes($s['fin']);
            if ($at >= $start && $at < $end) {
                return (int) $n;
            }
            if (abs($at - $start) < $bestDistance) {
                $bestDistance = abs($at - $start);
                $best = (int) $n;
            }
        }

        return $best;
    }

    /** Inicio y fin de un turno en una fecha (hora local). */
    public static function shiftWindow(CarbonInterface|string $date, int $shift): array
    {
        $s = self::shifts()[$shift] ?? throw new \InvalidArgumentException("Turno {$shift} no configurado.");
        $day = Carbon::parse($date)->toDateString();

        return [Carbon::parse("{$day} {$s['inicio']}"), Carbon::parse("{$day} {$s['fin']}")];
    }

    /** "L-Mi-V" a partir de [1, 3, 5]. */
    public static function weekdaysLabel(array $days): string
    {
        sort($days);

        return implode('-', array_map(fn ($d) => self::WEEKDAYS[(int) $d] ?? '?', $days));
    }

    /** Restringe una consulta de study_types a los tipos que son sesión de hemodiálisis. */
    public static function sessionTypeScope(Builder $query): Builder
    {
        $needle = mb_strtolower((string) config('hemodialisis.tipo_sesion', 'hemodi'));

        return $query->whereRaw('LOWER('.$query->qualifyColumn('name').') LIKE ?', ['%'.$needle.'%']);
    }

    /**
     * Texto legible de una nota guardada en HTML: saltos de línea donde había
     * párrafos, renglones o viñetas, sin etiquetas ni entidades. Nunca se pinta el HTML tal cual.
     */
    public static function legacyText(?string $html): string
    {
        $html = (string) $html;
        if ($html === '') {
            return '';
        }
        $text = preg_replace('/<\s*(script|style)[^>]*>.*?<\/\s*\1\s*>/is', '', $html);
        $text = preg_replace('/<\s*br\s*\/?>/i', "\n", $text);
        $text = preg_replace('/<\s*li[^>]*>/i', "\n• ", $text);
        $text = preg_replace('/<\/\s*li\s*>/i', '', $text);
        $text = preg_replace('/<\/\s*(p|div|tr|h[1-6]|table|ul|ol)\s*>/i', "\n", $text);
        $text = preg_replace('/<\/\s*t[dh]\s*>/i', "\t", $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);
        $text = preg_replace("/[ \t]+\n/", "\n", $text);
        $text = preg_replace("/\n{3,}/", "\n\n", $text);

        return trim($text);
    }
}

<?php

namespace App\Services;

use App\Models\Achievement;
use App\Models\Interpretation;
use App\Models\ResidentProfile;
use App\Models\ResidentStat;
use App\Models\UserAchievement;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Motor de gamificación del Hospital Escuela (Fase 3).
 *
 * En cada evento (práctica creada / práctica calificada) recalcula un snapshot de métricas del
 * residente desde la tabla `interpretations`, persiste los agregados en `resident_stats` y evalúa
 * el catálogo de logros/anti-logros (config-driven: cada Achievement trae metric/op/threshold).
 *
 * Diseño deliberado: NO es invasivo (el residente nunca ve un cronómetro presionándolo) y es
 * idempotente (un logro ya desbloqueado no se vuelve a otorgar). Los anti-logros NO suman XP ni
 * van al certificado; empiezan a evaluarse a partir del día 4 de inscripción (periodo de gracia).
 */
class ResidentStatsService
{
    /** Umbrales de XP por nivel (índice 0 = nivel 1). Config-driven. */
    public const LEVELS = [0, 200, 500, 1000, 2000, 3500, 5500, 8000, 11000, 15000];

    /** Anti-gaming: máximo de prácticas que CUENTAN por día (las demás no suman a logros/XP). */
    public const DAILY_CAP = 12;

    /** Anti-gaming: tiempo mínimo de redacción (seg) para que una práctica cuente (evita copy-paste). */
    public const MIN_SECONDS = 20;

    /** Logros recién desbloqueados en el último refresh (para animación/confeti en la UI). */
    public array $newlyUnlocked = [];

    public const LEVEL_TITLES = [
        1 => 'Aspirante', 2 => 'Aprendiz', 3 => 'Practicante', 4 => 'Competente',
        5 => 'Avanzado', 6 => 'Experto', 7 => 'Especialista', 8 => 'Maestro Jr.',
        9 => 'Virtuoso', 10 => 'Leyenda',
    ];

    public static function levelTitle(int $level): string
    {
        return self::LEVEL_TITLES[$level] ?? 'Aspirante';
    }

    /** Hook al crear una práctica. */
    public function recordPractice(Interpretation $practice): void
    {
        $this->refresh($practice->user_id);
    }

    /** Hook al calificar una práctica. */
    public function recordGrade(Interpretation $practice): void
    {
        $this->refresh($practice->user_id);
    }

    /**
     * Recalcula el snapshot del residente, persiste agregados y evalúa logros.
     * Seguro de llamar para cualquier usuario (si no es residente, simplemente no hace daño).
     */
    public function refresh(int $userId): ResidentStat
    {
        $snap = $this->snapshot($userId);

        // Anti-gaming: la XP y los logros de volumen usan las prácticas CONTADAS (de calidad y con
        // tope diario), no el total crudo. La calidad se premia con el promedio (grade_sum).
        $xp = $snap['counted_count'] * 10 + (int) $snap['grade_sum'];
        $level = $this->levelFor($xp);

        $stat = ResidentStat::updateOrCreate(['user_id' => $userId], [
            'practices_count' => $snap['practices_count'],
            'graded_count' => $snap['graded_count'],
            'official_count' => $snap['corrections_received'],
            'grade_avg' => $snap['grade_avg'],
            'best_grade' => $snap['best_grade'],
            'worst_grade' => $snap['worst_grade'],
            'xp' => $xp,
            'level' => $level,
            'current_streak' => $snap['current_streak'],
            'longest_streak' => $snap['longest_streak'],
            'last_activity_date' => $snap['last_activity_date'],
            'corrections_received' => $snap['corrections_received'],
        ]);

        $this->newlyUnlocked = $this->evaluate($userId, $snap);

        return $stat->fresh();
    }

    private function levelFor(int $xp): int
    {
        $level = 1;
        foreach (self::LEVELS as $i => $threshold) {
            if ($xp >= $threshold) {
                $level = $i + 1;
            }
        }
        return $level;
    }

    /** Calcula todas las métricas del residente desde sus interpretaciones de práctica. */
    public function snapshot(int $userId): array
    {
        $practices = Interpretation::where('user_id', $userId)
            ->where('kind', 'practica')
            ->get(['id', 'grade', 'draft_seconds', 'study_type_id', 'created_at', 'impresion', 'diagnoses', 'used_template', 'text']);

        // Anti-gaming — práctica de CALIDAD: trae impresión + al menos un diagnóstico CIE + tiempo
        // de redacción razonable (>= MIN_SECONDS si se registró). Solo estas suman a logros de volumen.
        $qualified = $practices->filter(function ($p) {
            $hasImpresion = filled($p->impresion);
            $hasDx = is_array($p->diagnoses) ? count($p->diagnoses) > 0 : filled($p->diagnoses);
            $enoughTime = $p->draft_seconds === null || $p->draft_seconds >= self::MIN_SECONDS;
            return $hasImpresion && $hasDx && $enoughTime;
        });
        // Tope diario: de las de calidad, cuentan máximo DAILY_CAP por día.
        $counted = $qualified->groupBy(fn ($p) => $p->created_at?->toDateString())
            ->map(fn ($g) => min($g->count(), self::DAILY_CAP))->sum();

        $graded = $practices->whereNotNull('grade');
        $grades = $graded->pluck('grade');

        // Rachas de días consecutivos con al menos una práctica.
        $days = $practices->map(fn ($p) => $p->created_at?->toDateString())->filter()->unique()->sort()->values();
        [$current, $longest] = $this->streaks($days->all());

        // Máximo de prácticas en un mismo día.
        $perDay = $practices->groupBy(fn ($p) => $p->created_at?->toDateString())->map->count();

        // Conteos por franja horaria.
        $night = $practices->filter(function ($p) {
            $h = (int) $p->created_at?->format('H');
            return $h >= 21 || $h < 6;
        })->count();
        $early = $practices->filter(function ($p) {
            $h = (int) $p->created_at?->format('H');
            return $h >= 5 && $h < 8;
        })->count();

        // Correcciones recibidas (prácticas que el maestro convirtió en oficial corregida).
        $corrections = Interpretation::where('kind', 'oficial')
            ->whereIn('practice_source_id', $practices->pluck('id'))->count();

        $lastDate = $days->last();
        $profile = ResidentProfile::where('user_id', $userId)->first();
        $enrolled = $profile?->enrolled_at ?? $profile?->created_at;
        $daysEnrolled = $enrolled ? Carbon::parse($enrolled)->startOfDay()->diffInDays(Carbon::today()) : 0;
        $daysSinceLast = $lastDate ? Carbon::parse($lastDate)->diffInDays(Carbon::today()) : null;

        return [
            'practices_count' => $practices->count(),     // total crudo (para mostrar)
            'qualified_count' => $qualified->count(),       // de calidad (sin tope diario)
            'counted_count' => $counted,                    // de calidad + tope diario (logros/XP)
            'graded_count' => $graded->count(),
            'grade_sum' => (int) $grades->sum(),
            'grade_avg' => $grades->count() ? round($grades->avg(), 2) : null,
            'best_grade' => $grades->max(),
            'worst_grade' => $grades->min(),
            'perfect_count' => $graded->where('grade', 100)->count(),
            'high_count' => $graded->where('grade', '>=', 90)->count(),
            'pass_count' => $graded->where('grade', '>=', 60)->count(),
            'fail_count' => $graded->where('grade', '<', 60)->count(),
            'day_max' => $perDay->max() ?? 0,
            'night_count' => $night,
            'early_count' => $early,
            'variety' => $practices->pluck('study_type_id')->unique()->count(),
            // Eficiencia por plantilla vs creatividad (escritura libre con contenido sustancial).
            'template_uses' => $qualified->filter(fn ($p) => $p->used_template)->count(),
            'free_writes' => $qualified->filter(fn ($p) => ! $p->used_template && mb_strlen((string) $p->text) >= 200)->count(),
            'fast_count' => $practices->filter(fn ($p) => $p->draft_seconds && $p->draft_seconds <= 300)->count(),
            'slow_count' => $practices->filter(fn ($p) => $p->draft_seconds && $p->draft_seconds >= 1800)->count(),
            'corrections_received' => $corrections,
            'current_streak' => $current,
            'longest_streak' => $longest,
            'last_activity_date' => $lastDate,
            'days_since_last' => $daysSinceLast,
            'days_enrolled' => $daysEnrolled,
        ];
    }

    /** Racha actual y máxima a partir de una lista ordenada de fechas (Y-m-d). */
    private function streaks(array $days): array
    {
        if (empty($days)) {
            return [0, 0];
        }
        $longest = 1; $run = 1;
        for ($i = 1; $i < count($days); $i++) {
            $prev = Carbon::parse($days[$i - 1]);
            $cur = Carbon::parse($days[$i]);
            if ($prev->copy()->addDay()->isSameDay($cur)) {
                $run++;
            } else {
                $run = 1;
            }
            $longest = max($longest, $run);
        }
        // Racha actual: ¿la última fecha es hoy o ayer? si no, racha rota.
        $last = Carbon::parse(end($days));
        $current = ($last->isToday() || $last->isYesterday()) ? $run : 0;
        return [$current, $longest];
    }

    /**
     * Evalúa el catálogo de logros/anti-logros contra el snapshot y desbloquea lo que aplique.
     * Devuelve los Achievement recién desbloqueados (para la animación/confeti de la UI).
     */
    public function evaluate(int $userId, array $snap): array
    {
        $unlocked = UserAchievement::where('user_id', $userId)->pluck('achievement_id')->all();
        $achievements = Achievement::where('active', true)->orderBy('sort')->get();

        // Periodo de gracia: los anti-logros no se evalúan antes del día 4 de inscripción.
        $graceOver = ($snap['days_enrolled'] ?? 0) >= 4;

        $newly = [];
        foreach ($achievements as $a) {
            if (in_array($a->id, $unlocked, true)) {
                continue;
            }
            if ($a->kind === 'antilogro' && ! $graceOver) {
                continue;
            }
            if ($a->key === 'platino') {
                continue; // se evalúa al final
            }

            $met = $a->metric === 'special'
                ? $this->special($a->key, $snap)
                : $this->compare($snap[$a->metric] ?? null, $a->op, $a->threshold);

            if ($met) {
                $this->unlock($userId, $a, $snap);
                $newly[] = $a;
            }
        }

        // Trofeo de Platino: TODOS los demás logros y anti-logros desbloqueados.
        $platino = $achievements->firstWhere('key', 'platino');
        if ($platino && ! in_array($platino->id, $unlocked, true)) {
            $totalOthers = $achievements->where('key', '!=', 'platino')->count();
            $haveCount = count(array_unique([...$unlocked, ...array_map(fn ($a) => $a->id, $newly)]));
            if ($totalOthers > 0 && $haveCount >= $totalOthers) {
                $this->unlock($userId, $platino, $snap);
                $newly[] = $platino;
            }
        }

        // Solo los LOGROS animan con confeti (los anti-logros no se festejan).
        return array_values(array_filter($newly, fn ($a) => $a->kind === 'logro'));
    }

    private function compare($value, string $op, ?int $threshold): bool
    {
        if ($value === null || $threshold === null) {
            return false;
        }
        return match ($op) {
            '>=' => $value >= $threshold,
            '>' => $value > $threshold,
            '<=' => $value <= $threshold,
            '<' => $value < $threshold,
            '==' => $value == $threshold,
            default => false,
        };
    }

    /** Lógica especial para logros que no se reducen a una métrica simple. */
    private function special(string $key, array $snap): bool
    {
        return match ($key) {
            // Anti-logro "Residente Huevón": 3+ días sin registrar práctica (tras periodo de gracia).
            'antilogro_huevon' => ($snap['days_since_last'] ?? 0) >= 3,
            // Anti-logro "Fantasma": inscrito 7+ días y sin una sola práctica.
            'antilogro_fantasma' => ($snap['days_enrolled'] ?? 0) >= 7 && $snap['practices_count'] === 0,
            // Anti-logro "Minimalista": inscrito 7+ días y entre 1 y 4 prácticas (apenas activo).
            'antilogro_minimalista' => ($snap['days_enrolled'] ?? 0) >= 7
                && $snap['practices_count'] >= 1 && $snap['practices_count'] <= 4,
            // Anti-logro "Monotemático": 20+ prácticas pero de un solo tipo de estudio.
            'antilogro_monotematico' => $snap['practices_count'] >= 20 && ($snap['variety'] ?? 0) <= 1,
            // Anti-logro "En el limbo": 7+ días sin actividad.
            'antilogro_abandono' => ($snap['days_since_last'] ?? 0) >= 7,
            default => false,
        };
    }

    private function unlock(int $userId, Achievement $a, array $snap): void
    {
        DB::transaction(function () use ($userId, $a, $snap) {
            UserAchievement::firstOrCreate(
                ['user_id' => $userId, 'achievement_id' => $a->id],
                ['unlocked_at' => Carbon::now(), 'meta' => ['metric' => $a->metric, 'value' => $snap[$a->metric] ?? null]],
            );
        });
    }
}

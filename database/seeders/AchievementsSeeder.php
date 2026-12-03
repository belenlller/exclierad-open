<?php

namespace Database\Seeders;

use App\Models\Achievement;
use Illuminate\Database\Seeder;

/**
 * Catálogo de logros y anti-logros del Hospital Escuela (Fase 3 — Residentes Aplicados).
 * Idempotente (updateOrCreate por key). Config-driven: metric/op/threshold los evalúa
 * ResidentStatsService. Los anti-logros otorgan 0 XP y NO van al certificado / Cuadro de Honor.
 */
class AchievementsSeeder extends Seeder
{
    public function run(): void
    {
        $sort = 0;
        foreach ($this->catalog() as $row) {
            $row['sort'] = $sort++;
            Achievement::updateOrCreate(['key' => $row['key']], $row);
        }
    }

    private function catalog(): array
    {
        // [key, name, description, kind, category, icon, tier, points, metric, op, threshold]
        return [
            // ---------- VOLUMEN (cuentan solo prácticas de CALIDAD con tope diario: counted_count) ----------
            $this->a('primera_practica', 'Primer Trazo', 'Tu primera práctica de calidad (con impresión y diagnóstico).', 'logro', 'volumen', 'Footprints', 'bronce', 50, 'counted_count', 1),
            $this->a('dedicado', 'Dedicado', '25 prácticas de calidad.', 'logro', 'volumen', 'Activity', 'bronce', 80, 'counted_count', 25),
            $this->a('meta_50', 'Meta 50', '50 prácticas de calidad.', 'logro', 'volumen', 'Target', 'bronce', 100, 'counted_count', 50),
            $this->a('meta_100', 'Meta 100', '100 prácticas de calidad.', 'logro', 'volumen', 'Target', 'plata', 200, 'counted_count', 100),
            $this->a('meta_200', 'Meta 200', '200 prácticas de calidad.', 'logro', 'volumen', 'Target', 'plata', 350, 'counted_count', 200),
            $this->a('incansable', 'Incansable', '300 prácticas de calidad.', 'logro', 'volumen', 'Flame', 'oro', 600, 'counted_count', 300),
            $this->a('meta_500', 'Meta 500', '500 prácticas de calidad.', 'logro', 'volumen', 'Trophy', 'oro', 700, 'counted_count', 500),
            $this->a('meta_800', 'Meta 800', '800 prácticas de calidad.', 'logro', 'volumen', 'Trophy', 'oro', 1000, 'counted_count', 800),
            $this->a('meta_1000', 'Meta 1000', '1000 prácticas de calidad — élite del programa.', 'logro', 'volumen', 'Crown', 'platino', 1500, 'counted_count', 1000),

            // ---------- RACHAS ----------
            $this->a('racha_relampago', 'Relámpago', '5 días seguidos de práctica.', 'logro', 'racha', 'Zap', 'bronce', 100, 'current_streak', 5),
            $this->a('racha_3', 'Constante', 'Racha de 3 días con práctica.', 'logro', 'racha', 'CalendarCheck', 'bronce', 80, 'longest_streak', 3),
            $this->a('racha_7', 'Semana Perfecta', 'Racha de 7 días con práctica.', 'logro', 'racha', 'CalendarCheck', 'plata', 200, 'longest_streak', 7),
            $this->a('racha_14', 'Imparable', 'Racha de 14 días con práctica.', 'logro', 'racha', 'CalendarHeart', 'oro', 400, 'longest_streak', 14),
            $this->a('racha_30', 'Mes de Hierro', 'Racha de 30 días con práctica.', 'logro', 'racha', 'CalendarRange', 'platino', 800, 'longest_streak', 30),

            // ---------- CALIDAD ----------
            $this->a('primera_calificada', 'Primera Evaluación', 'Tu maestro calificó tu primera práctica.', 'logro', 'calidad', 'BadgeCheck', 'bronce', 50, 'graded_count', 1),
            $this->a('consistente', 'Consistente', '20 prácticas calificadas.', 'logro', 'calidad', 'ClipboardCheck', 'plata', 250, 'graded_count', 20),
            $this->a('centurion_calificado', 'Centurión', '100 prácticas calificadas.', 'logro', 'calidad', 'ShieldCheck', 'oro', 600, 'graded_count', 100),
            $this->a('nota_perfecta', 'Diez Perfecto', 'Una práctica calificada con 100.', 'logro', 'calidad', 'Star', 'oro', 300, 'best_grade', 100),
            $this->a('perfeccionista', 'Perfeccionista', '5 prácticas con calificación de 100.', 'logro', 'calidad', 'Stars', 'platino', 600, 'perfect_count', 5),
            $this->a('sobresaliente', 'Sobresaliente', '5 prácticas con 90 o más.', 'logro', 'calidad', 'Award', 'plata', 250, 'high_count', 5),
            $this->a('impecable', 'Impecable', '20 prácticas con 90 o más.', 'logro', 'calidad', 'Medal', 'oro', 450, 'high_count', 20),
            $this->a('promedio_85', 'Promedio Alto', 'Promedio de 85 o más.', 'logro', 'calidad', 'TrendingUp', 'plata', 300, 'grade_avg', 85),
            $this->a('honor', 'Cuadro de Honor', 'Promedio de 90 o más.', 'logro', 'calidad', 'GraduationCap', 'oro', 500, 'grade_avg', 90),
            $this->a('promedio_95', 'Excelencia', 'Promedio de 95 o más.', 'logro', 'calidad', 'Gem', 'oro', 700, 'grade_avg', 95),
            $this->a('resiliente', 'Resiliente', 'Aprendiste de 10 correcciones del maestro.', 'logro', 'calidad', 'RefreshCw', 'plata', 200, 'corrections_received', 10),

            // ---------- TIEMPO ----------
            $this->a('velocista', 'Velocista', 'Una práctica resuelta en menos de 5 min.', 'logro', 'tiempo', 'Timer', 'bronce', 80, 'fast_count', 1),
            $this->a('rafaga', 'Ráfaga', '10 prácticas en menos de 5 min cada una.', 'logro', 'tiempo', 'Gauge', 'plata', 250, 'fast_count', 10),
            $this->a('madrugador', 'Madrugador', '5 prácticas entre 5 y 8 a.m.', 'logro', 'tiempo', 'Sunrise', 'plata', 150, 'early_count', 5),
            $this->a('nocturno', 'Búho de Guardia', '5 prácticas en horario nocturno.', 'logro', 'tiempo', 'Moon', 'plata', 150, 'night_count', 5),
            $this->a('guardia_de_hierro', 'Guardia de Hierro', '20 prácticas en horario nocturno.', 'logro', 'tiempo', 'MoonStar', 'oro', 400, 'night_count', 20),
            $this->a('maraton', 'Maratón', '10 prácticas en un mismo día.', 'logro', 'tiempo', 'Rocket', 'oro', 350, 'day_max', 10),

            // ---------- VARIEDAD ----------
            $this->a('explorador', 'Explorador', '5 tipos de estudio distintos.', 'logro', 'variedad', 'Compass', 'bronce', 120, 'variety', 5),
            $this->a('polivalente', 'Polivalente', '15 tipos de estudio distintos.', 'logro', 'variedad', 'Layers', 'plata', 300, 'variety', 15),
            $this->a('enciclopedico', 'Enciclopédico', '30 tipos de estudio distintos.', 'logro', 'variedad', 'Library', 'oro', 550, 'variety', 30),

            // ---------- EFICIENCIA POR PLANTILLA (usar plantillas de calidad) ----------
            $this->a('plantilla_10', 'Plantillero', 'Usaste plantillas en 10 prácticas de calidad.', 'logro', 'eficiencia', 'LayoutTemplate', 'bronce', 80, 'template_uses', 10),
            $this->a('plantilla_20', 'Eficiente', 'Usaste plantillas en 20 prácticas.', 'logro', 'eficiencia', 'LayoutTemplate', 'bronce', 120, 'template_uses', 20),
            $this->a('plantilla_50', 'Optimizador', 'Usaste plantillas en 50 prácticas.', 'logro', 'eficiencia', 'Gauge', 'plata', 250, 'template_uses', 50),
            $this->a('plantilla_100', 'Maestro de Plantillas', 'Usaste plantillas en 100 prácticas.', 'logro', 'eficiencia', 'Gauge', 'plata', 400, 'template_uses', 100),
            $this->a('plantilla_200', 'Productivo', 'Usaste plantillas en 200 prácticas.', 'logro', 'eficiencia', 'Zap', 'oro', 600, 'template_uses', 200),
            $this->a('plantilla_500', 'Veloz y Preciso', 'Usaste plantillas en 500 prácticas.', 'logro', 'eficiencia', 'Rocket', 'oro', 900, 'template_uses', 500),
            $this->a('plantilla_1000', 'Eficiencia Total', 'Usaste plantillas en 1000 prácticas.', 'logro', 'eficiencia', 'Crown', 'platino', 1500, 'template_uses', 1000),

            // ---------- RESIDENTE CREATIVO (escritura libre con contenido sustancial) ----------
            $this->a('creativo_10', 'Pluma Propia', '10 prácticas redactadas de forma libre (sin plantilla).', 'logro', 'creatividad', 'PenLine', 'bronce', 90, 'free_writes', 10),
            $this->a('creativo_20', 'Residente Creativo', '20 reportes escritos a tu estilo.', 'logro', 'creatividad', 'PenLine', 'bronce', 140, 'free_writes', 20),
            $this->a('creativo_50', 'Narrador', '50 reportes de escritura libre.', 'logro', 'creatividad', 'Feather', 'plata', 280, 'free_writes', 50),
            $this->a('creativo_100', 'Autor', '100 reportes de escritura libre.', 'logro', 'creatividad', 'Feather', 'plata', 450, 'free_writes', 100),
            $this->a('creativo_200', 'Estilo Propio', '200 reportes de escritura libre.', 'logro', 'creatividad', 'BookOpen', 'oro', 650, 'free_writes', 200),
            $this->a('creativo_500', 'Voz Clínica', '500 reportes de escritura libre.', 'logro', 'creatividad', 'BookOpen', 'oro', 950, 'free_writes', 500),
            $this->a('creativo_1000', 'Creatividad Total', '1000 reportes de escritura libre.', 'logro', 'creatividad', 'Crown', 'platino', 1500, 'free_writes', 1000),

            // ---------- ANTI-LOGROS (no van al certificado; desde el día 4) ----------
            $this->a('antilogro_huevon', 'Residente Huevón', '3+ días sin registrar una sola práctica.', 'antilogro', 'antilogro', 'Bed', 'bronce', 0, 'special', null),
            $this->a('antilogro_fantasma', 'Fantasma', 'Una semana inscrito y cero prácticas.', 'antilogro', 'antilogro', 'Ghost', 'bronce', 0, 'special', null),
            $this->a('antilogro_minimalista', 'Minimalista', 'Una semana y apenas un puñado de prácticas.', 'antilogro', 'antilogro', 'Minus', 'bronce', 0, 'special', null),
            $this->a('antilogro_abandono', 'En el Limbo', '7+ días sin actividad.', 'antilogro', 'antilogro', 'CloudOff', 'bronce', 0, 'special', null),
            $this->a('antilogro_monotematico', 'Monotemático', '20+ prácticas, siempre del mismo tipo.', 'antilogro', 'antilogro', 'Copy', 'bronce', 0, 'special', null),
            $this->a('antilogro_reprobado', 'Tropezón', 'Una práctica reprobada (menos de 60).', 'antilogro', 'antilogro', 'ThumbsDown', 'bronce', 0, 'fail_count', 1),
            $this->a('antilogro_reincidente', 'Reincidente', '5 prácticas reprobadas.', 'antilogro', 'antilogro', 'AlertTriangle', 'bronce', 0, 'fail_count', 5),
            $this->a('antilogro_dedazo', 'Dedazo', '5 prácticas tuvieron que corregirse a oficial.', 'antilogro', 'antilogro', 'Eraser', 'bronce', 0, 'corrections_received', 5),
            $this->a('antilogro_tortuga', 'Tortuga', '3 prácticas con más de 30 min de redacción.', 'antilogro', 'antilogro', 'Turtle', 'bronce', 0, 'slow_count', 3),
            $this->a('antilogro_bajon', 'Bajón', 'Promedio por debajo de 70.', 'antilogro', 'antilogro', 'TrendingDown', 'bronce', 0, 'grade_avg', 70, '<'),
            $this->a('antilogro_inconsistente', 'Inconsistente', 'Una práctica con 40 o menos.', 'antilogro', 'antilogro', 'Shuffle', 'bronce', 0, 'worst_grade', 40, '<='),

            // ---------- TROFEO DE PLATINO ----------
            $this->a('platino', 'Trofeo de Platino', 'Desbloqueaste TODOS los logros y anti-logros del programa.', 'logro', 'especial', 'Crown', 'platino', 3000, 'special', null),
        ];
    }

    private function a(string $key, string $name, string $desc, string $kind, string $cat, string $icon, string $tier, int $pts, string $metric, ?int $threshold, string $op = '>='): array
    {
        return [
            'key' => $key, 'name' => $name, 'description' => $desc, 'kind' => $kind,
            'category' => $cat, 'icon' => $icon, 'tier' => $tier, 'points' => $pts,
            'metric' => $metric, 'op' => $op, 'threshold' => $threshold, 'active' => true,
        ];
    }
}

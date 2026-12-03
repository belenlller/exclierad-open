<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\Achievement;
use App\Models\ResidentProfile;
use App\Models\ResidentStat;
use App\Models\User;
use App\Models\UserAchievement;
use App\Services\ResidentStatsService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Hospital Escuela — Docencia (Fases 2 y 3).
 * Programa "Residentes Aplicados": inscripción/tutela, tablero docente con ranking y gamificación,
 * perfil del residente (XP, niveles, trofeos) y Cuadro de Honor imprimible.
 */
class DocenciaController extends Controller
{
    public function __construct(private ResidentStatsService $stats) {}

    public function index(Request $request): Response
    {
        $user = Auth::user();
        $isTeacher = Gate::allows('gestionar-docencia');

        $catalog = Achievement::where('active', true)->orderBy('sort')->get()
            ->map(fn ($a) => [
                'id' => $a->id, 'key' => $a->key, 'name' => $a->name, 'description' => $a->description,
                'kind' => $a->kind, 'category' => $a->category, 'icon' => $a->icon,
                'tier' => $a->tier, 'points' => $a->points,
            ]);

        // Roster de residentes con sus estadísticas (refrescadas perezosamente).
        $profiles = ResidentProfile::with(['user:id,name,active', 'mentor:id,name'])
            ->where('active', true)->get();

        $residents = $profiles->map(function ($p) {
            $stat = ResidentStat::firstWhere('user_id', $p->user_id)
                ?? $this->stats->refresh($p->user_id);
            $unlocked = UserAchievement::with('achievement:id,key,kind')
                ->where('user_id', $p->user_id)->get();
            return [
                'user_id' => $p->user_id,
                'name' => $p->user?->name,
                'grade' => $p->grade,
                'program' => $p->program,
                'rotation' => $p->rotation,
                'mentor' => $p->mentor?->name,
                'mentor_id' => $p->mentor_id,
                'enrolled_at' => $p->enrolled_at?->toDateString(),
                'xp' => $stat->xp,
                'level' => $stat->level,
                'level_title' => ResidentStatsService::levelTitle($stat->level),
                'practices_count' => $stat->practices_count,
                'graded_count' => $stat->graded_count,
                'grade_avg' => $stat->grade_avg,
                'best_grade' => $stat->best_grade,
                'current_streak' => $stat->current_streak,
                'longest_streak' => $stat->longest_streak,
                'logros' => $unlocked->where('achievement.kind', 'logro')->count(),
                'antilogros' => $unlocked->where('achievement.kind', 'antilogro')->count(),
                'achievement_keys' => $unlocked->pluck('achievement.key')->values(),
            ];
        })->sortByDesc('xp')->values();

        // Ranking por programa (+ posición global).
        $byProgram = $residents->groupBy('program')->map(fn ($g) => $g->values());

        // Perfil propio si el usuario es residente.
        $myProfile = null;
        if ($user->role === UserRole::RADIOLOGO_RESIDENTE) {
            $myProfile = $residents->firstWhere('user_id', $user->id);
        }

        return Inertia::render('Docencia', [
            'isTeacher' => $isTeacher,
            // Cuenta DEMO (is_demo) en una base de demostración: habilita el reinicio de gamificación.
            'isDemo' => (bool) $user->is_demo && ! \App\Support\DemoAccess::clinicLive(),
            'residents' => $residents,
            'byProgram' => $byProgram,
            'catalog' => $catalog,
            'myProfile' => $myProfile,
            'levelTitles' => ResidentStatsService::LEVEL_TITLES,
            'levelThresholds' => ResidentStatsService::LEVELS,
            // Catálogos para inscribir (solo el maestro los usa).
            'candidates' => $isTeacher ? User::where('role', UserRole::RADIOLOGO_RESIDENTE)
                ->where('active', true)
                ->whereNotIn('id', $profiles->pluck('user_id'))
                ->get(['id', 'name']) : [],
            'mentors' => $isTeacher ? User::where('role', UserRole::RADIOLOGO_MAESTRO)
                ->where('active', true)->get(['id', 'name']) : [],
            'grades' => ['R1', 'R2', 'R3', 'R4'],
            'successMessage' => session('success'),
            'errorMessage' => session('error'),
        ]);
    }

    /** Inscribe o actualiza la inscripción de un residente (maestro/admin). */
    public function enroll(Request $request)
    {
        if (! Gate::allows('gestionar-docencia')) {
            abort(403);
        }
        $validated = $request->validate([
            'user_id' => 'required|exists:users,id',
            'grade' => 'required|string|max:8',
            'program' => 'required|string|max:120',
            'rotation' => 'nullable|string|max:120',
            'mentor_id' => 'nullable|exists:users,id',
        ]);

        ResidentProfile::updateOrCreate(
            ['user_id' => $validated['user_id']],
            [
                'grade' => $validated['grade'],
                'program' => $validated['program'],
                'rotation' => $validated['rotation'] ?? null,
                'mentor_id' => $validated['mentor_id'] ?? null,
                'enrolled_at' => Carbon::today(),
                'active' => true,
            ],
        );
        $this->stats->refresh($validated['user_id']);

        return redirect()->back()->with('success', 'Residente inscrito en el programa.');
    }

    /** Da de baja (desactiva) la inscripción. */
    public function unenroll(Request $request, $userId)
    {
        if (! Gate::allows('gestionar-docencia')) {
            abort(403);
        }
        ResidentProfile::where('user_id', $userId)->update(['active' => false]);
        return redirect()->back()->with('success', 'Residente dado de baja del programa.');
    }

    /**
     * Reinicia la gamificación de los residentes DEMO (borra logros, stats y prácticas) para volver a
     * mostrar el desbloqueo de logros en una demo. SOLO cuentas demo (is_demo) y nunca con la base en
     * vivo (clinic_live) — no toca datos reales.
     */
    public function resetGamification(Request $request)
    {
        abort_if(\App\Support\DemoAccess::clinicLive(), 404);
        abort_unless((bool) Auth::user()->is_demo, 403);

        $ids = User::where('is_demo', true)->where('role', UserRole::RADIOLOGO_RESIDENTE)->pluck('id');
        UserAchievement::whereIn('user_id', $ids)->delete();
        ResidentStat::whereIn('user_id', $ids)->delete();
        \App\Models\Interpretation::whereIn('user_id', $ids)->where('kind', 'practica')->delete();

        return redirect()->back()->with('success', 'Gamificación de residentes demo reiniciada: los logros se desbloquearán de nuevo al practicar.');
    }

    /** Cuadro de Honor — diploma imprimible (firmable por titulares y director). Solo logros. */
    public function honorRoll(Request $request, $userId, ResidentStatsService $stats)
    {
        $profile = ResidentProfile::with(['user', 'mentor'])->where('user_id', $userId)->firstOrFail();
        $stat = ResidentStat::firstWhere('user_id', $userId) ?? $stats->refresh($userId);
        // Solo LOGROS van al certificado (los anti-logros nunca).
        $logros = UserAchievement::with('achievement')
            ->where('user_id', $userId)->get()
            ->filter(fn ($ua) => $ua->achievement && $ua->achievement->kind === 'logro')
            ->sortByDesc(fn ($ua) => $ua->achievement->points)
            ->values();

        // Impresos v2: diploma sin número de página (es una sola hoja enmarcada).
        $pdf = \App\Support\Impresos\Pdf::fromView('pdf.honor-roll', [
            'profile' => $profile,
            'stat' => $stat,
            'levelTitle' => ResidentStatsService::levelTitle($stat->level),
            'logros' => $logros,
            'today' => Carbon::today()->isoFormat('D [de] MMMM [de] YYYY'),
        ], 'a4', 'landscape', pageNumbers: false);

        return $pdf->stream("cuadro-de-honor-{$profile->user?->name}.pdf");
    }
}

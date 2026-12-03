<?php

namespace App\Http\Controllers\Informes;

use App\Domain\Informes\ReportGroups;
use App\Enums\StudyStatus;
use App\Http\Controllers\Controller;
use App\Models\Interpretation;
use App\Models\ReportGroup;
use App\Models\Study;
use App\Support\Informes\StudyScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Combinar estudios bajo un mismo informe y dividirlos (matriz 2, renglones 14 y 25). Ver el estado
 * pide `escribir-interpretacion`; combinar, separar y deshacer, `aprobar-interpretacion` (quien firma
 * informes). En los dos casos el usuario debe ver cada estudio (StudyScope). La regla vive en
 * App\Domain\Informes\ReportGroups.
 */
class ReportGroupController extends Controller
{
    private const MAX_CANDIDATES = 60;

    public function show(Request $request, Study $study): JsonResponse
    {
        $user = $request->user();
        abort_unless(StudyScope::allows($user, $study), 404);
        $typeId = (int) $request->validate(['study_type_id' => 'required|integer'])['study_type_id'];
        $group = ReportGroups::activeFor($study->id, $typeId);

        $role = null;
        if ($group) {
            $role = (int) $group->primary_study_id === $study->id && (int) $group->primary_study_type_id === $typeId ? 'principal' : 'miembro';
        }

        return response()->json([
            'group' => $group ? ReportGroups::describe($group) : null,
            'role' => $role,
            'candidates' => $group ? [] : $this->candidates($request, $study, $typeId),
            'can_manage' => $user->can('aprobar-interpretacion'),
        ]);
    }

    public function store(Request $request, Study $study): JsonResponse
    {
        abort_unless(StudyScope::allows($request->user(), $study), 404);
        $data = $request->validate([
            'study_type_id' => 'required|integer',
            'members' => 'required|array|min:1|max:10',
            'members.*.study_id' => 'required|integer',
            'members.*.study_type_id' => 'required|integer',
        ]);
        $group = ReportGroups::combine($request->user(), ['study_id' => $study->id, 'study_type_id' => $data['study_type_id']], $data['members'], $request);

        return response()->json(['group' => ReportGroups::describe($group), 'role' => 'principal', 'candidates' => []], 201);
    }

    public function removeMember(Request $request, ReportGroup $group): JsonResponse
    {
        abort_if($group->dissolved_at, 404);
        abort_unless($group->primaryStudy && StudyScope::allows($request->user(), $group->primaryStudy), 404);
        $data = $request->validate(['study_id' => 'required|integer', 'study_type_id' => 'required|integer']);
        ReportGroups::removeMember($request->user(), $group, (int) $data['study_id'], (int) $data['study_type_id'], $request);
        $group->refresh();

        return response()->json(['group' => $group->dissolved_at ? null : ReportGroups::describe($group)]);
    }

    public function dissolve(Request $request, ReportGroup $group): JsonResponse
    {
        abort_if($group->dissolved_at, 404);
        abort_unless($group->primaryStudy && StudyScope::allows($request->user(), $group->primaryStudy), 404);
        ReportGroups::dissolve($request->user(), $group, $request);

        return response()->json(['group' => null]);
    }

    /** Otros servicios del mismo paciente que se pueden combinar con este (visibles, sin firmar, sin combinación). */
    private function candidates(Request $request, Study $study, int $typeId): array
    {
        $studies = StudyScope::apply(Study::query(), $request->user())
            ->where('patient_id', $study->patient_id)
            ->whereNotIn('status', [StudyStatus::CANCELADO->value, StudyStatus::AGENDADO->value])
            ->with('studyTypes:id,name,modality_id,is_interpretable', 'studyTypes.modality:id,code')
            ->orderByDesc('study_date')->limit(30)->get();
        $approved = Interpretation::whereIn('study_id', $studies->pluck('id'))->where('kind', 'oficial')->where('is_current', true)
            ->where('status', StudyStatus::APROBADO->value)->get(['study_id', 'study_type_id'])
            ->map(fn ($i) => $i->study_id.'-'.$i->study_type_id)->flip();

        $out = [];
        foreach ($studies as $s) {
            foreach ($s->studyTypes->where('is_interpretable', true) as $t) {
                $key = $s->id.'-'.$t->id;
                if (($s->id === $study->id && $t->id === $typeId) || isset($approved[$key]) || ReportGroups::activeFor($s->id, $t->id)) {
                    continue;
                }
                $out[] = ['study_id' => $s->id, 'study_type_id' => $t->id, 'folio' => '#'.$s->id, 'service' => $t->name,
                    'modality' => $t->modality?->code, 'date' => $s->study_date?->toDateString()];
                if (count($out) >= self::MAX_CANDIDATES) {
                    return $out;
                }
            }
        }

        return $out;
    }
}

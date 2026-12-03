<?php

namespace App\Http\Controllers\Matriz2;

use App\Http\Controllers\Controller;
use App\Models\AgendaBlock;
use App\Models\AgendaHoliday;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Modality;
use App\Models\StudyType;
use App\Models\TestConflictRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Agenda › Reglas y festivos (matriz 2, renglones 52 y 54): reglas de conflicto entre pruebas, días festivos y
 * bloqueos por modalidad. Ver: quien ve la agenda. Reglas y festivos: quien gestiona catálogos. Bloqueos por
 * modalidad: quien opera la agenda (igual que los bloqueos por equipo). Todo cambio queda en bitácora.
 */
class AgendaRulesController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Matriz2/ReglasAgenda', [
            'rules' => TestConflictRule::with(['studyType:id,name', 'otherStudyType:id,name'])->orderByDesc('active')->orderBy('id')->get()
                ->map(fn (TestConflictRule $r) => [
                    'id' => $r->id, 'type' => $r->type, 'type_label' => TestConflictRule::TYPES[$r->type] ?? $r->type,
                    'study_type' => $r->studyType?->name, 'other_study_type' => $r->otherStudyType?->name, 'hours' => $r->hours,
                    'allowed_gender' => $r->allowed_gender, 'min_age' => $r->min_age, 'max_age' => $r->max_age,
                    'message' => $r->message, 'active' => $r->active,
                ]),
            'holidays' => AgendaHoliday::with('branch:id,name')->whereDate('date', '>=', now()->subMonths(1)->toDateString())->orderBy('date')->get()
                ->map(fn (AgendaHoliday $h) => ['id' => $h->id, 'date' => $h->date->toDateString(), 'name' => $h->name, 'branch' => $h->branch?->name]),
            'modalityBlocks' => AgendaBlock::with(['branch:id,name', 'modality:id,code,name'])->whereNotNull('modality_id')
                ->where('ends_at', '>=', now())->orderBy('starts_at')->get()
                ->map(fn (AgendaBlock $b) => ['id' => $b->id, 'branch' => $b->branch?->name, 'modality' => $b->modality?->code.' · '.$b->modality?->name,
                    'starts_at' => $b->starts_at->toIso8601String(), 'ends_at' => $b->ends_at->toIso8601String(), 'reason' => $b->reason]),
            'catalogs' => [
                'studyTypes' => StudyType::where('active', true)->orderBy('name')->get(['id', 'name']),
                'branches' => Branch::visibleTo($user)->active()->ordered()->get(['id', 'name']),
                'modalities' => Modality::orderBy('code')->get(['id', 'code', 'name']),
                'types' => collect(TestConflictRule::TYPES)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            ],
            'can' => ['rules' => Gate::allows('gestionar-catalogos'), 'blocks' => Gate::allows('operar-agenda')],
        ]);
    }

    public function storeRule(Request $request): RedirectResponse
    {
        abort_unless(Gate::allows('gestionar-catalogos'), 403);
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(TestConflictRule::TYPES))],
            'study_type_id' => ['required', 'integer', 'exists:study_types,id'],
            'other_study_type_id' => ['nullable', 'integer', 'exists:study_types,id', 'different:study_type_id',
                Rule::requiredIf(fn () => $request->input('type') !== 'patient')],
            'hours' => ['nullable', 'integer', 'min:1', 'max:8760', Rule::requiredIf(fn () => in_array($request->input('type'), ['min_interval', 'max_interval'], true))],
            'allowed_gender' => ['nullable', Rule::in(['F', 'M'])],
            'min_age' => ['nullable', 'integer', 'min:0', 'max:130'],
            'max_age' => ['nullable', 'integer', 'min:0', 'max:130', 'gte:min_age'],
            'message' => ['nullable', 'string', 'max:255'],
        ]);
        if ($data['type'] === 'patient' && empty($data['allowed_gender']) && ! isset($data['min_age']) && ! isset($data['max_age'])) {
            return back()->withErrors(['allowed_gender' => 'La regla por paciente necesita sexo o edad.']);
        }
        if ($data['type'] === 'patient') {
            $data['other_study_type_id'] = null;
        }
        $rule = TestConflictRule::create($data + ['created_by' => $request->user()->id, 'active' => true]);
        $this->audit($request, 'AGENDA_CONFLICT_RULE_CREATED', "Regla de conflicto #{$rule->id} ({$rule->type}) creada.");

        return back()->with('success', 'Regla guardada.');
    }

    public function toggleRule(Request $request, TestConflictRule $rule): RedirectResponse
    {
        abort_unless(Gate::allows('gestionar-catalogos'), 403);
        $rule->update(['active' => ! $rule->active]);
        $this->audit($request, 'AGENDA_CONFLICT_RULE_TOGGLED', "Regla de conflicto #{$rule->id} ".($rule->active ? 'activada' : 'desactivada').'.');

        return back()->with('success', $rule->active ? 'Regla activada.' : 'Regla desactivada.');
    }

    public function storeHoliday(Request $request): RedirectResponse
    {
        abort_unless(Gate::allows('gestionar-catalogos'), 403);
        $data = $request->validate([
            'date' => ['required', 'date'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'name' => ['required', 'string', 'max:120'],
        ]);
        $holiday = AgendaHoliday::create($data + ['created_by' => $request->user()->id]);
        $this->audit($request, 'AGENDA_HOLIDAY_CREATED', "Día festivo {$holiday->date->toDateString()} ({$holiday->name}).");

        return back()->with('success', 'Día festivo guardado.');
    }

    public function destroyHoliday(Request $request, AgendaHoliday $holiday): RedirectResponse
    {
        abort_unless(Gate::allows('gestionar-catalogos'), 403);
        $holiday->delete();
        $this->audit($request, 'AGENDA_HOLIDAY_REMOVED', "Día festivo {$holiday->date->toDateString()} ({$holiday->name}) quitado.");

        return back()->with('success', 'Día festivo quitado.');
    }

    public function storeModalityBlock(Request $request): RedirectResponse
    {
        abort_unless(Gate::allows('operar-agenda'), 403);
        $data = $request->validate([
            'branch_id' => ['required', Rule::exists('branches', 'id')->where('active', true)],
            'modality_id' => ['required', 'integer', 'exists:modalities,id'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        abort_unless($request->user()->canActInBranch((int) $data['branch_id']), 403);
        $block = AgendaBlock::create($data + ['created_by' => $request->user()->id]);
        $this->audit($request, 'AGENDA_BLOCK_CREATE', "Bloqueo de agenda #{$block->id} por modalidad ({$data['reason']}).");

        return back()->with('success', 'Bloqueo por modalidad guardado.');
    }

    private function audit(Request $request, string $action, string $description): void
    {
        AuditLog::create([
            'user_id' => $request->user()->id, 'action' => $action, 'description' => $description,
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);
    }
}

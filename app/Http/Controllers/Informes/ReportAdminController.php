<?php

namespace App\Http\Controllers\Informes;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Equipment;
use App\Models\Interpretation;
use App\Models\Modality;
use App\Models\Study;
use App\Models\User;
use App\Support\Informes\StudyScope;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Administración de informes (cédula 121): informes vigentes con su estado e historial de versiones,
 * con filtros por paciente, fecha, descripción del estudio, radiólogo asignado, sala o modalidad y
 * estado del informe. Mismo alcance que la bandeja de Procedimientos.
 */
class ReportAdminController extends Controller
{
    public const STATES = ['borrador' => 'Borrador', 'aprobado' => 'Firmado'];

    public function index(Request $request)
    {
        $user = $request->user();
        $f = $request->validate([
            'patient' => 'nullable|string|max:120',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'description' => 'nullable|string|max:120',
            'radiologist_id' => 'nullable|integer',
            'modality_id' => 'nullable|integer',
            'equipment_id' => 'nullable|integer',
            'state' => 'nullable|in:borrador,aprobado',
        ]);

        $query = Interpretation::query()
            ->where('kind', 'oficial')->where('is_current', true)
            ->whereHas('study', function ($s) use ($user, $f) {
                StudyScope::apply($s, $user)->where('status', '!=', \App\Enums\StudyStatus::CANCELADO->value);
                if (! empty($f['patient'])) {
                    $s->whereHas('patient', fn ($p) => $p->buscar($f['patient']));
                }
                if (! empty($f['from'])) {
                    $s->whereDate('study_date', '>=', $f['from']);
                }
                if (! empty($f['to'])) {
                    $s->whereDate('study_date', '<=', $f['to']);
                }
                if (! empty($f['radiologist_id'])) {
                    $s->where('radiologist_id', $f['radiologist_id']);
                }
                if (! empty($f['equipment_id'])) {
                    $s->where('equipment_id', $f['equipment_id']);
                }
            })
            ->when($f['description'] ?? null, fn ($q, $d) => $q->whereHas('studyType', fn ($t) => $t->where('name', 'like', '%'.$d.'%')))
            ->when($f['modality_id'] ?? null, fn ($q, $m) => $q->whereHas('studyType', fn ($t) => $t->where('modality_id', $m)))
            ->when(($f['state'] ?? null) === 'aprobado', fn ($q) => $q->where('status', 11))
            ->when(($f['state'] ?? null) === 'borrador', fn ($q) => $q->where('status', '!=', 11));

        // Quien solo consulta no ve borradores (InterpretationPolicy::view).
        if (! $user->can('escribir-interpretacion')) {
            $query->where('status', 11);
        }

        $page = $query->with(['study:id,patient_id,study_date,radiologist_id,equipment_id,status,branch_id',
            'study.patient:id,first_name,paternal_last_name,maternal_last_name',
            'study.radiologist:id,name', 'study.equipment:id,name',
            'studyType:id,name,modality_id', 'studyType.modality:id,code', 'user:id,name', 'approver:id,name'])
            ->orderByDesc(Study::select('study_date')->whereColumn('studies.id', 'interpretations.study_id'))
            ->paginate(50)->withQueryString();

        $versionCounts = Interpretation::query()
            ->whereIn('study_id', $page->getCollection()->pluck('study_id'))
            ->where('kind', 'oficial')
            ->selectRaw('study_id, study_type_id, COUNT(*) as n')->groupBy('study_id', 'study_type_id')->get()
            ->mapWithKeys(fn ($r) => [$r->study_id.'-'.$r->study_type_id => (int) $r->n]);

        $rows = $page->getCollection()->map(fn (Interpretation $i) => [
            'id' => $i->id,
            'study_id' => $i->study_id,
            'study_date' => $i->study?->study_date?->toDateString(),
            'patient' => $i->study?->patient?->full_name,
            'service' => $i->studyType?->name,
            'modality' => $i->studyType?->modality?->code,
            'equipment' => $i->study?->equipment?->name,
            'radiologist' => $i->study?->radiologist?->name,
            'author' => $i->user?->name,
            'approved' => (int) $i->status === 11,
            'approved_by' => $i->approver?->name,
            'approved_at' => $i->approved_at?->toIso8601String(),
            'version' => $i->version,
            'versions' => $versionCounts[$i->study_id.'-'.$i->study_type_id] ?? 1,
        ]);

        return Inertia::render('Informes/Administracion', [
            'rows' => $rows,
            'pagination' => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'total' => $page->total()],
            'filters' => $f,
            'states' => self::STATES,
            'radiologists' => User::whereIn('role', [UserRole::MEDICO, UserRole::RADIOLOGO_MAESTRO])->where('active', true)->orderBy('name')->get(['id', 'name']),
            'modalities' => Modality::orderBy('name')->get(['id', 'name', 'code']),
            'equipment' => Equipment::orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** Árbol de plantillas y frases (117, 124, 125) y servicios con doble lectura (127). */
    public function templates(Request $request)
    {
        $user = $request->user();

        return Inertia::render('Informes/Plantillas', [
            'canWrite' => $user->can('escribir-interpretacion'),
            'isAdmin' => $user->can('es-admin'),
            'canConfigure' => $user->can('gestionar-catalogos'),
            'studyTypes' => \App\Models\StudyType::where('active', true)->orderBy('name')->get(['id', 'name', 'double_reading', 'is_interpretable', 'report_signature_levels']),
            'forms' => \App\Models\FormDefinition::where('purpose', 'estructurada')->where('active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** Historial de versiones de un informe (lo que el usuario puede leer). */
    public function versions(Request $request, Interpretation $interpretation)
    {
        $user = $request->user();
        abort_unless($interpretation->study && StudyScope::allows($user, $interpretation->study), 404);
        $all = Interpretation::with(['user:id,name', 'approver:id,name'])
            ->where('study_id', $interpretation->study_id)->where('study_type_id', $interpretation->study_type_id)
            ->where('kind', 'oficial')->orderByDesc('version')->get();

        return response()->json(['versions' => StudyScope::visibleInterpretations($user, $all)->map(function (Interpretation $i) {
            $i->prepareForScreen();

            return [
                'id' => $i->id, 'version' => $i->version, 'is_current' => (bool) $i->is_current,
                'approved' => (int) $i->status === 11, 'author' => $i->user?->name, 'approved_by' => $i->approver?->name,
                'created_at' => $i->created_at?->toIso8601String(), 'approved_at' => $i->approved_at?->toIso8601String(),
                'tecnica' => $i->tecnica, 'text' => $i->text_plain ?? $i->text, 'impresion' => $i->impresion,
            ];
        })->values()]);
    }
}

<?php

namespace App\Http\Controllers\Matriz2;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ProcedureCode;
use App\Models\Study;
use App\Models\StudyProcedureCode;
use App\Models\StudyType;
use App\Models\StudyTypeProcedureCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Matriz 2, renglón 59: códigos de procedimientos CIE-9-MC y CIE-10. El catálogo se carga por CSV (código,
 * descripción) con la edición que la institución tenga; cada tipo de estudio lleva sus códigos por omisión y cada
 * estudio registra los suyos. Catálogo y omisiones: quien gestiona catálogos. Registro en el estudio: quien opera
 * la lista de trabajo o escribe interpretaciones. Todo en bitácora.
 */
class ProcedureCodeController extends Controller
{
    private const MAX_ROWS = 50000;

    public function page(): Response
    {
        abort_unless(Gate::allows('gestionar-catalogos'), 403);

        return Inertia::render('Matriz2/CodigosProcedimiento', [
            'systems' => collect(ProcedureCode::SYSTEMS)->map(fn ($l, $v) => ['value' => $v, 'label' => $l, 'count' => ProcedureCode::where('system', $v)->count()])->values(),
            'studyTypes' => StudyType::where('active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($t) => [
                'id' => $t->id, 'name' => $t->name,
                'codes' => StudyTypeProcedureCode::where('study_type_id', $t->id)->get(['system', 'code'])->map(fn ($c) => "{$c->system}:{$c->code}")->values(),
            ]),
        ]);
    }

    public function import(Request $request): RedirectResponse
    {
        abort_unless(Gate::allows('gestionar-catalogos'), 403);
        $data = $request->validate([
            'system' => ['required', Rule::in(array_keys(ProcedureCode::SYSTEMS))],
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:20480'],
        ]);
        // En el demo público, el CSV cuenta contra el tope diario de las cuentas demo (UploadQuota).
        \App\Support\UploadQuota::consume($request->user(), \App\Support\UploadQuota::ARCHIVOS, (int) $request->file('file')->getSize());
        $fh = fopen($request->file('file')->getRealPath(), 'r');
        $rows = 0;
        $batch = [];
        $now = now();
        DB::transaction(function () use ($fh, $data, &$rows, &$batch, $now) {
            while (($row = fgetcsv($fh)) !== false && $rows < self::MAX_ROWS) {
                $code = trim((string) ($row[0] ?? ''));
                $desc = trim((string) ($row[1] ?? ''));
                if ($code === '' || $desc === '' || ! preg_match('/^[A-Za-z0-9.\-]{1,20}$/', $code)
                    || in_array(mb_strtolower($code), ['codigo', 'code', 'clave', 'cve'], true)) {
                    continue; // encabezado o renglón inválido
                }
                $batch[] = ['system' => $data['system'], 'code' => strtoupper($code), 'description' => mb_substr($desc, 0, 500), 'created_at' => $now, 'updated_at' => $now];
                $rows++;
                if (count($batch) >= 500) {
                    ProcedureCode::upsert($batch, ['system', 'code'], ['description', 'updated_at']);
                    $batch = [];
                }
            }
            if ($batch) {
                ProcedureCode::upsert($batch, ['system', 'code'], ['description', 'updated_at']);
            }
        });
        fclose($fh);
        AuditLog::create([
            'user_id' => $request->user()->id, 'action' => 'PROCEDURE_CODES_IMPORTED',
            'description' => "Catálogo {$data['system']}: {$rows} códigos cargados desde archivo.",
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', "Se cargaron {$rows} códigos.");
    }

    public function search(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100'], 'system' => ['nullable', Rule::in(array_keys(ProcedureCode::SYSTEMS))]]);
        $q = trim($data['q']);

        return response()->json(ProcedureCode::query()
            ->when($data['system'] ?? null, fn ($w, $s) => $w->where('system', $s))
            ->where(fn ($w) => $w->where('code', 'like', $q.'%')->orWhere('description', 'like', '%'.$q.'%'))
            ->orderBy('code')->limit(20)->get(['system', 'code', 'description']));
    }

    public function setStudyTypeCodes(Request $request, StudyType $studyType): RedirectResponse
    {
        abort_unless(Gate::allows('gestionar-catalogos'), 403);
        $data = $request->validate(['codes' => ['present', 'array', 'max:20'], 'codes.*' => ['string', 'regex:/^(CIE9MC|CIE10PCS):[A-Z0-9.\-]{1,20}$/']]);
        DB::transaction(function () use ($studyType, $data) {
            StudyTypeProcedureCode::where('study_type_id', $studyType->id)->delete();
            foreach (array_unique($data['codes']) as $c) {
                [$system, $code] = explode(':', $c, 2);
                StudyTypeProcedureCode::create(['study_type_id' => $studyType->id, 'system' => $system, 'code' => $code]);
            }
        });
        AuditLog::create([
            'user_id' => $request->user()->id, 'action' => 'STUDY_TYPE_PROCEDURE_CODES_SET',
            'description' => "Códigos de procedimiento de «{$studyType->name}»: ".(implode(', ', $data['codes']) ?: 'ninguno').'.',
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', 'Códigos guardados.');
    }

    public function studyCodes(Request $request, Study $study): JsonResponse
    {
        $this->authorize('view', $study);

        return response()->json($this->studyPayload($study), 200, ['Cache-Control' => 'no-store']);
    }

    public function addStudyCode(Request $request, Study $study): JsonResponse
    {
        $this->authorize('update', $study); // escritura: el acceso temporal solo deja ver (StudyPolicy::update)
        abort_unless(Gate::any(['operar-worklist', 'escribir-interpretacion']), 403);
        $data = $request->validate(['system' => ['required', Rule::in(array_keys(ProcedureCode::SYSTEMS))], 'code' => ['required', 'string', 'max:20']]);
        $entry = ProcedureCode::where('system', $data['system'])->where('code', strtoupper($data['code']))->first();
        abort_unless($entry, 422, 'El código no está en el catálogo cargado.');
        StudyProcedureCode::firstOrCreate(['study_id' => $study->id, 'system' => $entry->system, 'code' => $entry->code],
            ['description' => $entry->description, 'created_by' => $request->user()->id]);
        $this->auditStudy($request, $study, 'STUDY_PROCEDURE_CODE_ADDED', "Código {$entry->system} {$entry->code} registrado.");

        return response()->json($this->studyPayload($study));
    }

    public function removeStudyCode(Request $request, Study $study, StudyProcedureCode $code): JsonResponse
    {
        $this->authorize('update', $study); // escritura: el acceso temporal solo deja ver (StudyPolicy::update)
        abort_unless(Gate::any(['operar-worklist', 'escribir-interpretacion']), 403);
        abort_unless($code->study_id === $study->id, 404);
        $code->delete();
        $this->auditStudy($request, $study, 'STUDY_PROCEDURE_CODE_REMOVED', "Código {$code->system} {$code->code} quitado.");

        return response()->json($this->studyPayload($study));
    }

    /** @return array<string, mixed> */
    private function studyPayload(Study $study): array
    {
        $typeIds = $study->studyTypes()->pluck('study_types.id');
        $suggested = StudyTypeProcedureCode::whereIn('study_type_id', $typeIds)->get(['system', 'code'])
            ->map(fn ($c) => ['system' => $c->system, 'code' => $c->code, 'description' => ProcedureCode::where('system', $c->system)->where('code', $c->code)->value('description')])
            ->unique(fn ($c) => $c['system'].$c['code'])->values();

        return [
            'codes' => StudyProcedureCode::where('study_id', $study->id)->orderBy('system')->orderBy('code')->get(['id', 'system', 'code', 'description']),
            'suggested' => $suggested,
            'systems' => collect(ProcedureCode::SYSTEMS)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            'catalog_loaded' => ProcedureCode::exists(),
        ];
    }

    private function auditStudy(Request $request, Study $study, string $action, string $description): void
    {
        AuditLog::create([
            'user_id' => $request->user()->id, 'action' => $action, 'study_id' => $study->id, 'patient_id' => $study->patient_id,
            'description' => $description, 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);
    }
}

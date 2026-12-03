<?php

namespace App\Http\Controllers;

use App\Domain\Pacs\PacsLinker;
use App\Enums\StudyStatus;
use App\Models\AuditLog;
use App\Models\PacsStudy;
use App\Models\Study;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Bandeja de ligado PACS: lo que `rad:pacs-ligar` no pudo ligar con seguridad (por revisar o sin
 * coincidencia). El personal confirma un candidato, reasigna a otro folio, descarta o devuelve la decisión
 * al comando. Cada decisión queda en `audit_log` (antes y después). Permiso: `revisar-pacs`.
 */
class PacsReviewController extends Controller
{
    private const STATES = [PacsStudy::REVIEW, PacsStudy::UNMATCHED, PacsStudy::LINKED, PacsStudy::IGNORED];

    public function index(Request $request): Response
    {
        $state = in_array($request->query('estado'), self::STATES, true) ? $request->query('estado') : PacsStudy::REVIEW;
        $search = trim((string) $request->query('q', ''));

        // Por unidad: quien no ve todas solo revisa lo de su sede (ver PacsStudy::scopeVisibleTo).
        $query = PacsStudy::query()->visibleTo($request->user())->where('state', $state)
            ->with(['studies' => fn ($q) => $q->with(['patient:id,first_name,paternal_last_name,maternal_last_name,birth_date', 'studyTypes:id,name']),
                'reviewer:id,name']);
        if ($search !== '') {
            // Por número de expediente del DICOM, folio ligado o StudyInstanceUID: sin buscar por nombre aquí.
            $query->where(fn ($q) => $q->where('dicom_patient_id', $search)
                ->orWhere('study_instance_uid', $search)
                ->orWhereHas('links', fn ($l) => $l->where('study_id', ctype_digit($search) ? (int) $search : 0)));
        }
        $page = $query->orderByDesc('study_date')->orderByDesc('id')->paginate(25)->withQueryString();

        $candidateIds = collect($page->items())->flatMap(fn (PacsStudy $p) => $p->candidate_study_ids ?? [])->unique()->values();
        $candidates = Study::whereKey($candidateIds)
            ->with(['patient:id,first_name,paternal_last_name,maternal_last_name,birth_date', 'studyTypes:id,name'])
            ->get(['id', 'patient_id', 'study_date', 'status'])->keyBy('id');

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'PACS_REVIEW_VIEW',
            'description' => "Bandeja de ligado PACS ({$state})",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return Inertia::render('PacsRevision', [
            'state' => $state,
            'search' => $search,
            'counts' => collect(self::STATES)->mapWithKeys(fn ($s) => [$s => PacsStudy::visibleTo($request->user())->where('state', $s)->count()]),
            'items' => collect($page->items())->map(fn (PacsStudy $p) => [
                'id' => $p->id,
                'uid' => $p->study_instance_uid,
                'dicom' => [
                    'patient_id' => $p->dicom_patient_id,
                    'patient_name' => $p->dicom_patient_name ? str_replace('^', ' ', $p->dicom_patient_name) : null,
                    'birth_date' => $p->dicom_birth_date?->toDateString(),
                    'study_date' => $p->study_date?->toDateString(),
                    'modalities' => $p->modalityList(),
                    'description' => $p->description,
                    'series' => (int) $p->series_count,
                    'instances' => (int) $p->instances_count,
                ],
                'matched_by' => $p->matched_by,
                'note' => $p->match_note,
                // Sede leída (código del Accession o equipo) y el equipo DICOM, para decidir en la bandeja.
                'site_code' => $p->site_code,
                'device' => trim(implode(' ', array_filter([$p->device_manufacturer, $p->device_model]))
                    .($p->station_name ? ' · '.$p->station_name : '')) ?: null,
                'reviewed' => $p->reviewed_at ? ['by' => $p->reviewer?->name, 'at' => $p->reviewed_at->toIso8601String()] : null,
                'thumb_url' => route('imagenes.miniatura', $p),
                'linked' => $p->studies->map(fn (Study $s) => $this->studyRow($s))->values(),
                'candidates' => collect($p->candidate_study_ids ?? [])->map(fn ($id) => $candidates->get($id))->filter()
                    ->map(fn (Study $s) => $this->studyRow($s))->values(),
            ]),
            'pagination' => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** GET /imagenes/revision/folio/{study}: vista previa del folio al que se quiere reasignar. */
    public function lookup(Study $study): JsonResponse
    {
        $this->ensureBranch($study->branch_id, 404);
        $study->load(['patient:id,first_name,paternal_last_name,maternal_last_name,birth_date', 'studyTypes:id,name']);

        return response()->json($this->studyRow($study), 200, ['Cache-Control' => 'no-store']);
    }

    /** POST confirmar: liga a los candidatos escogidos (todos del mismo paciente). */
    public function confirm(Request $request, PacsStudy $pacsStudy, PacsLinker $linker): RedirectResponse
    {
        $v = $request->validate([
            'study_ids' => ['required', 'array', 'min:1', 'max:10'],
            'study_ids.*' => ['integer', 'exists:studies,id'],
        ]);
        $this->guardPacs($request, $pacsStudy);
        $this->assertSamePatient($v['study_ids']);
        $this->guardStudies($v['study_ids']);
        $linker->confirm($pacsStudy, $v['study_ids'], $request->user());

        return back()->with('success', 'Ligado confirmado.');
    }

    /** POST reasignar: a otro folio que el personal teclea (y, si se pide, a los demás de ese día). */
    public function reassign(Request $request, PacsStudy $pacsStudy, PacsLinker $linker): RedirectResponse
    {
        $v = $request->validate([
            'study_id' => ['required', 'integer', 'exists:studies,id'],
        ]);
        $this->guardPacs($request, $pacsStudy);
        $this->guardStudies([(int) $v['study_id']]);
        $linker->confirm($pacsStudy, [(int) $v['study_id']], $request->user(), 'PACS_LINK_REASSIGNED');

        return back()->with('success', 'Estudio reasignado.');
    }

    /** POST descartar: no corresponde a ningún estudio de la app (prueba, fantoma, otro centro). */
    public function discard(Request $request, PacsStudy $pacsStudy, PacsLinker $linker): RedirectResponse
    {
        $this->guardPacs($request, $pacsStudy);
        $v = $request->validate(['motivo' => ['required', 'string', 'min:3', 'max:160']]);
        $linker->discard($pacsStudy, $request->user(), $v['motivo']);

        return back()->with('success', 'Estudio descartado.');
    }

    /** POST reabrir: quita la decisión manual y deja que el comando vuelva a emparejar. */
    public function reopen(Request $request, PacsStudy $pacsStudy, PacsLinker $linker): RedirectResponse
    {
        $this->guardPacs($request, $pacsStudy);
        $linker->reopen($pacsStudy, $request->user());

        return back()->with('success', 'Se volvió a emparejar automáticamente.');
    }

    private function studyRow(Study $s): array
    {
        $p = $s->patient;

        return [
            'id' => $s->id,
            'date' => $s->study_date?->toDateString(),
            'types' => $s->studyTypes->pluck('name')->implode(', '),
            'status' => $s->status instanceof StudyStatus ? $s->status->label() : (string) $s->status,
            'patient' => $p ? [
                'id' => $p->id,
                'full_name' => $p->full_name,
                'birth_date' => $p->birth_date?->toDateString() === '1900-01-01' ? null : $p->birth_date?->toDateString(),
            ] : null,
        ];
    }

    /** El estudio DICOM es de la bandeja de la persona (si no, para ella no existe). */
    private function guardPacs(Request $request, PacsStudy $pacsStudy): void
    {
        abort_unless(PacsStudy::visibleTo($request->user())->whereKey($pacsStudy->id)->exists(), 404);
    }

    /** Solo se liga a folios de una unidad donde la persona puede actuar. */
    private function guardStudies(array $studyIds): void
    {
        foreach (Study::whereKey($studyIds)->pluck('branch_id')->unique() as $branchId) {
            $this->ensureBranch($branchId);
        }
    }

    private function assertSamePatient(array $studyIds): void
    {
        if (Study::whereKey($studyIds)->distinct()->count('patient_id') > 1) {
            throw ValidationException::withMessages(['study_ids' => 'Una sesión DICOM es de un solo paciente: elige estudios del mismo expediente.']);
        }
    }
}

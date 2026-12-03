<?php

namespace App\Http\Controllers;

use App\Domain\Hemodialysis\DialysisHistory;
use App\Enums\StudyStatus;
use App\Http\Controllers\Concerns\GuardsDialysisSession;
use App\Models\DocumentSeal;
use App\Models\HemodialysisNote;
use App\Models\Interpretation;
use App\Models\Study;
use App\Services\DocumentSealService;
use App\Support\Hemodialysis;
use App\Support\Impresos\Pdf;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Hemodiálisis — nota de sesión (NOM-004): captura con rangos validados, firma de enfermería, firma
 * médica que cierra y sella, nueva versión para corregir lo firmado e impreso PDF con la marca de la
 * instancia. Una sesión registrada fuera del módulo muestra su nota previa (interpretación) como texto;
 * si esa nota no quedó aprobada, se le captura la nota estructurada como a cualquier otra (BM-13).
 */
class HemodialysisNoteController extends Controller
{
    use GuardsDialysisSession;

    public function show(Request $request, Study $study): Response
    {
        $this->guardStudy($request, $study);
        $study->load([
            'patient', 'payer:id,name', 'branch:id,name', 'studyTypes:id,name', 'radiologist:id,name',
            'dialysisSession.station:id,name,machine', 'dialysisSession.schedule',
            'currentHemodialysisNote.nurseSigner:id,name', 'currentHemodialysisNote.physicianSigner:id,name',
            'currentHemodialysisNote.editor:id,name',
        ]);
        $note = $study->currentHemodialysisNote;
        $session = $study->dialysisSession;

        $this->audit($request, 'HD_SESSION_VIEW', "Consulta de la sesión de hemodiálisis #{$study->id}", $study->patient_id, $study->id);

        return Inertia::render('Hemodialisis/Session', [
            'study' => [
                'id' => $study->id,
                'date' => $study->study_date?->toIso8601String(),
                'status' => $study->status?->value,
                'status_label' => $study->status?->label(),
                'cancelled' => $study->status === StudyStatus::CANCELADO,
                'cancel_reason' => $study->cancel_reason,
                'types' => $study->studyTypes->pluck('name')->implode(', '),
                'payer' => $study->payer?->name,
                'branch' => $study->branch?->name,
                'physician' => $study->radiologist?->name,
                'patient' => [
                    'id' => $study->patient_id,
                    'name' => $study->patient?->full_name,
                    'age' => $study->patient?->age,
                    'gender' => $study->patient?->gender,
                    'birth_date' => $study->patient?->birth_date?->toDateString(),
                ],
                'session' => $session ? [
                    'id' => $session->id,
                    'date' => $session->session_date,
                    'shift' => Hemodialysis::shiftLabel($session->shift),
                    'station' => $session->station?->name,
                    'machine' => $session->station?->machine,
                    'schedule' => $session->schedule?->label(),
                    'moved' => $session->moved_at !== null,
                    'move_reason' => $session->move_reason,
                ] : null,
            ],
            'note' => $note ? $this->noteData($note) : null,
            'defaults' => $note ? null : $this->defaultsFor($study),
            // Peso postdiálisis previo fijado por la sesión anterior: solo lectura en la pantalla (BM-17).
            'previousWeight' => $this->previousWeight($study),
            'versions' => $study->hemodialysisNotes()->with(['nurseSigner:id,name', 'physicianSigner:id,name'])->get()
                ->map(fn (HemodialysisNote $n) => [
                    'id' => $n->id,
                    'version' => $n->version,
                    'current' => (bool) $n->is_current,
                    'state' => HemodialysisNote::stateLabel($n->state()),
                    'nurse' => $n->nurseSigner?->name,
                    'physician' => $n->physicianSigner?->name,
                    'correction_reason' => $n->correction_reason,
                    'updated_at' => $n->updated_at?->toIso8601String(),
                ])->values(),
            'legacy' => $this->legacyNotes($study),
            // Sesiones anteriores del paciente (el médico no entra al expediente: aquí ve la tendencia).
            'history' => app(DialysisHistory::class)->forPatient($study->patient_id, 8, $study->id)['sessions'],
            'options' => [
                'access' => HemodialysisNote::ACCESS_TYPES,
                'anticoagulation' => HemodialysisNote::ANTICOAGULATION,
                'incidents' => HemodialysisNote::INCIDENTS,
            ],
            'ranges' => HemodialysisNote::ranges(),
            'labels' => HemodialysisNote::LABELS,
            'requiredForNurse' => HemodialysisNote::REQUIRED_FOR_NURSE,
            'can' => [
                // Las registradas fuera del módulo también se capturan, salvo que su nota previa esté aprobada (BM-13).
                'capture' => $study->status !== StudyStatus::CANCELADO && $this->capturable($study),
                'nursing' => Gate::allows('registrar-sesion-hemodialisis'),
                'sign_nurse' => Gate::allows('firmar-hemodialisis-enfermeria'),
                'medical' => Gate::allows('firmar-hemodialisis-medico'),
            ],
        ]);
    }

    /**
     * Guarda el borrador. Cada parte solo se escribe si no está firmada y si el usuario tiene el
     * permiso de esa parte; mandar un campo de una parte firmada se rechaza (no se ignora).
     */
    public function save(Request $request, Study $study): RedirectResponse
    {
        $this->guardCapture($request, $study);

        $nursingKeys = array_values(array_intersect(HemodialysisNote::NURSING_FIELDS, array_keys($request->all())));
        $medicalKeys = array_values(array_intersect(HemodialysisNote::MEDICAL_FIELDS, array_keys($request->all())));
        abort_if($nursingKeys !== [] && Gate::denies('registrar-sesion-hemodialisis'), 403);
        abort_if($medicalKeys !== [] && Gate::denies('firmar-hemodialisis-medico'), 403);
        if ($nursingKeys === [] && $medicalKeys === []) {
            throw ValidationException::withMessages(['note' => 'No hay datos que guardar.']);
        }

        $rules = array_filter(HemodialysisNote::rules(), fn ($k) => in_array(strtok($k, '.'), [...$nursingKeys, ...$medicalKeys], true), ARRAY_FILTER_USE_KEY);
        $data = $request->validate($rules, [], HemodialysisNote::LABELS);
        $data = $this->normalize($data, $nursingKeys, $medicalKeys);
        // El peso previo lo fija la sesión anterior, no lo que llegue del formulario (BM-17).
        if (in_array('previous_post_weight_kg', $nursingKeys, true) && ($fixed = $this->previousWeight($study))) {
            $data['previous_post_weight_kg'] = $fixed['post_weight_kg'];
        }
        $this->assertCoherent($data);

        $note = DB::transaction(function () use ($study, $data, $nursingKeys, $medicalKeys) {
            $note = HemodialysisNote::where('study_id', $study->id)->where('is_current', true)->lockForUpdate()->first();

            if ($note?->isClosed()) {
                throw ValidationException::withMessages(['note' => 'La nota está cerrada con la firma médica. Para corregirla crea una nueva versión.']);
            }
            if ($note?->isNurseSigned() && $nursingKeys !== []) {
                throw ValidationException::withMessages(['note' => 'La parte de enfermería ya está firmada. Para corregirla crea una nueva versión.']);
            }

            $note ??= new HemodialysisNote(['study_id' => $study->id, 'version' => 1, 'is_current' => true]);
            $note->fill(collect($data)->only([...$nursingKeys, ...$medicalKeys])->all());
            $note->interdialytic_gain_kg = ($note->pre_weight_kg !== null && $note->previous_post_weight_kg !== null)
                ? round((float) $note->pre_weight_kg - (float) $note->previous_post_weight_kg, 2)
                : null;
            $note->user_id = Auth::id();
            $note->save();

            // La sesión empezó: Agendado → En proceso.
            if (in_array($study->status, [StudyStatus::AGENDADO, StudyStatus::EN_ESPERA], true)) {
                $study->update(['status' => StudyStatus::EN_PROCESO]);
            }

            return $note;
        });

        $parts = array_filter([$nursingKeys ? 'enfermería' : null, $medicalKeys ? 'médica' : null]);
        $this->audit($request, 'HD_NOTE_SAVE', "Nota de hemodiálisis v{$note->version} guardada (parte ".implode(' y ', $parts).')',
            $study->patient_id, $study->id);

        return back()->with('success', 'Nota guardada (borrador).');
    }

    public function signNurse(Request $request, Study $study): RedirectResponse
    {
        $this->guardCapture($request, $study);

        $note = DB::transaction(function () use ($study) {
            $note = HemodialysisNote::where('study_id', $study->id)->where('is_current', true)->lockForUpdate()->first();
            if (! $note) {
                throw ValidationException::withMessages(['note' => 'Primero captura y guarda la nota.']);
            }
            if ($note->isNurseSigned()) {
                throw ValidationException::withMessages(['note' => 'La parte de enfermería ya está firmada.']);
            }
            $missing = $note->missingForNurse();
            if ($missing !== []) {
                throw ValidationException::withMessages(['note' => 'Para firmar falta: '.implode(', ', $missing).'.']);
            }

            $note->update(['nurse_signed_by' => Auth::id(), 'nurse_signed_at' => now()]);
            $this->advance($study, StudyStatus::EN_REVISION);

            return $note;
        });

        $this->audit($request, 'HD_NOTE_SIGN_NURSE', "Nota de hemodiálisis v{$note->version} firmada por enfermería", $study->patient_id, $study->id);

        return back()->with('success', 'Firmada por enfermería. La parte de enfermería ya no se edita.');
    }

    public function signPhysician(Request $request, Study $study): RedirectResponse
    {
        $this->guardCapture($request, $study);

        $note = DB::transaction(function () use ($study) {
            $note = HemodialysisNote::where('study_id', $study->id)->where('is_current', true)->lockForUpdate()->first();
            if (! $note?->isNurseSigned()) {
                throw ValidationException::withMessages(['note' => 'La firma médica va después de la de enfermería.']);
            }
            if ($note->isClosed()) {
                throw ValidationException::withMessages(['note' => 'La nota ya está cerrada.']);
            }
            if (trim((string) $note->medical_evolution) === '') {
                throw ValidationException::withMessages(['note' => 'Para firmar falta la evolución médica.']);
            }

            $note->update(['physician_signed_by' => Auth::id(), 'physician_signed_at' => now()]);
            app(DocumentSealService::class)->seal($note, $note->sealPayload());
            $this->advance($study, StudyStatus::APROBADO);

            return $note;
        });

        $this->audit($request, 'HD_NOTE_SIGN_PHYSICIAN', "Nota de hemodiálisis v{$note->version} cerrada y sellada con la firma médica",
            $study->patient_id, $study->id);

        return back()->with('success', 'Nota cerrada y sellada: es inmutable; una corrección crea una nueva versión.');
    }

    /** NOM-004: lo firmado no se toca. Nace la versión siguiente con los mismos datos y sin firmas. */
    public function correct(Request $request, Study $study): RedirectResponse
    {
        $this->guardCapture($request, $study);
        abort_if(Gate::denies('registrar-sesion-hemodialisis') && Gate::denies('firmar-hemodialisis-medico'), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], [], ['reason' => 'motivo']);

        $next = DB::transaction(function () use ($study, $data) {
            $current = HemodialysisNote::where('study_id', $study->id)->where('is_current', true)->lockForUpdate()->first();
            if (! $current?->isNurseSigned()) {
                throw ValidationException::withMessages(['note' => 'Un borrador sin firmas se corrige directamente.']);
            }

            $current->update(['is_current' => null]);
            $next = $current->replicate(['nurse_signed_by', 'nurse_signed_at', 'physician_signed_by', 'physician_signed_at', 'correction_reason']);
            $next->fill([
                'version' => $current->version + 1,
                'is_current' => true,
                'user_id' => Auth::id(),
                'correction_reason' => $data['reason'],
            ]);
            $next->save();

            return $next;
        });

        $this->audit($request, 'HD_NOTE_NEW_VERSION', "Nota de hemodiálisis v{$next->version} creada para corregir: {$data['reason']}",
            $study->patient_id, $study->id, ['version' => $next->version, 'motivo' => $data['reason']]);

        return back()->with('success', "Versión {$next->version} creada como borrador. La versión firmada se conserva en el historial.");
    }

    public function pdf(Request $request, Study $study)
    {
        $this->guardStudy($request, $study);
        $study->load(['patient', 'payer:id,name', 'branch:id,name', 'studyTypes:id,name', 'radiologist:id,name',
            'dialysisSession.station', 'dialysisSession.schedule']);

        $note = $request->filled('version')
            ? $study->hemodialysisNotes()->where('version', $request->integer('version'))->first()
            : $study->currentHemodialysisNote;
        $note?->load(['nurseSigner', 'physicianSigner']);
        $legacy = $note ? [] : $this->legacyNotes($study);
        abort_if(! $note && $legacy === [], 404);

        $this->audit($request, 'HD_NOTE_PDF', 'Impresión de la nota de hemodiálisis'.($note ? " v{$note->version}" : ' previa')." (sesión #{$study->id})",
            $study->patient_id, $study->id);

        // «Nota médica» en carta vertical con el membrete de la sede (Impresos v2) y «Página X de Y».
        return Pdf::fromView('pdf.hemodialysis-session', [
            'study' => $study,
            'patient' => $study->patient,
            'session' => $study->dialysisSession,
            'note' => $note,
            'legacy' => $legacy,
            'shiftLabel' => $study->dialysisSession ? Hemodialysis::shiftLabel($study->dialysisSession->shift) : null,
            // Sello electrónico de la nota cerrada (folio de integridad y fecha de sellado).
            'seal' => $note?->isClosed()
                ? DocumentSeal::where('sealable_type', HemodialysisNote::class)->where('sealable_id', $note->id)->orderByDesc('id')->first()
                : null,
        ])->stream("Nota medica HD-{$study->id}.pdf");
    }

    // ── Internos ──────────────────────────────────────────────────────────────────────────────

    /** Escribir exige una sesión capturable (ver `capturable`) y no cancelada. */
    private function guardCapture(Request $request, Study $study): void
    {
        $this->guardStudy($request, $study);
        abort_unless($this->capturable($study), 404);
        if ($study->status === StudyStatus::CANCELADO) {
            throw ValidationException::withMessages(['note' => 'La sesión está cancelada.']);
        }
    }

    /**
     * Lleva nota estructurada: la agendada en el módulo, la que ya tiene una, y la registrada fuera del
     * módulo cuya nota previa no quedó aprobada (agendada a futuro o sin dar). Una con su nota previa
     * aprobada es historia: se lee e imprime, no se recaptura (BM-13).
     */
    private function capturable(Study $study): bool
    {
        if ($study->dialysisSession()->exists() || $study->hemodialysisNotes()->exists()) {
            return true;
        }

        return ! Interpretation::where('study_id', $study->id)->where('is_current', true)->approved()->exists();
    }

    /** Avanza el estado del estudio solo por transiciones válidas de StudyStatus. */
    private function advance(Study $study, StudyStatus $to): void
    {
        if ($study->status === StudyStatus::AGENDADO && $to !== StudyStatus::EN_PROCESO) {
            $study->update(['status' => StudyStatus::EN_PROCESO]);
        }
        if ($study->status !== $to && $study->status->canTransitionTo($to)) {
            $study->update(['status' => $to]);
        }
    }

    /** Vacíos a null, controles intradiálisis sin renglones vacíos y en números, incidencias únicas. */
    private function normalize(array $data, array $nursingKeys, array $medicalKeys): array
    {
        foreach ([...$nursingKeys, ...$medicalKeys] as $key) {
            $value = $data[$key] ?? null;
            if (is_string($value)) {
                $value = trim($value) === '' ? null : trim($value);
            }
            $data[$key] = $value;
        }
        if (in_array('intra_controls', $nursingKeys, true)) {
            $rows = [];
            foreach ($data['intra_controls'] ?? [] as $row) {
                $clean = ['hora' => $row['hora']];
                foreach (['ta_sys', 'ta_dia', 'fc', 'qb', 'pv'] as $k) {
                    $clean[$k] = isset($row[$k]) && $row[$k] !== '' ? (int) $row[$k] : null;
                }
                $clean['nota'] = isset($row['nota']) && trim((string) $row['nota']) !== '' ? trim((string) $row['nota']) : null;
                $rows[] = $clean;
            }
            usort($rows, fn ($a, $b) => strcmp($a['hora'], $b['hora']));
            $data['intra_controls'] = $rows ?: null;
        }
        if (in_array('incidents', $nursingKeys, true)) {
            $data['incidents'] = array_values(array_unique($data['incidents'] ?? [])) ?: null;
        }

        return $data;
    }

    /** Reglas entre campos: diastólica menor que sistólica y desconexión después de la conexión. */
    private function assertCoherent(array $data): void
    {
        $errors = [];
        foreach (['pre', 'post'] as $p) {
            $sys = $data["{$p}_bp_sys"] ?? null;
            $dia = $data["{$p}_bp_dia"] ?? null;
            if ($sys !== null && $dia !== null && (int) $dia >= (int) $sys) {
                $errors["{$p}_bp_dia"] = 'La TA diastólica debe ser menor que la sistólica.';
            }
        }
        foreach ($data['intra_controls'] ?? [] as $i => $row) {
            if ($row['ta_sys'] !== null && $row['ta_dia'] !== null && $row['ta_dia'] >= $row['ta_sys']) {
                $errors["intra_controls.{$i}.ta_dia"] = "Control de las {$row['hora']}: la TA diastólica debe ser menor que la sistólica.";
            }
        }
        if (! empty($data['started_at']) && ! empty($data['ended_at']) && $data['ended_at'] <= $data['started_at']) {
            $errors['ended_at'] = 'La desconexión debe ser después de la conexión.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Para empezar una nota: la prescripción vigente sale de la nota más reciente del paciente (peso
     * seco, acceso, filtro, flujos, anticoagulación) y su peso postdiálisis es el «previo» de hoy.
     */
    /** null sin sesión previa: un arreglo vacío viaja como `[]` y en la pantalla no es un objeto (BM-04). */
    private function defaultsFor(Study $study): ?array
    {
        $previous = $this->previousNote($study);

        if (! $previous) {
            return null;
        }

        return [
            ...$previous->only(HemodialysisNote::CARRY_OVER),
            'previous_post_weight_kg' => $previous->post_weight_kg,
            'from_session' => $previous->study_id,
        ];
    }

    /** Nota vigente con firma de enfermería de la sesión anterior del paciente (la más reciente). */
    private function previousNote(Study $study): ?HemodialysisNote
    {
        return HemodialysisNote::query()
            ->select('hemodialysis_notes.*')
            ->join('studies', 'studies.id', '=', 'hemodialysis_notes.study_id')
            ->where('hemodialysis_notes.is_current', true)
            ->whereNotNull('hemodialysis_notes.nurse_signed_at')
            ->where('studies.patient_id', $study->patient_id)
            ->where('studies.id', '!=', $study->id)
            ->where('studies.study_date', '<', $study->study_date)
            ->orderByDesc('studies.study_date')
            ->first();
    }

    /**
     * BM-17: el «peso postdiálisis previo» es dato de la sesión anterior. Si esa sesión lo tiene, la nota
     * lo toma de ahí y no se edita; solo sin sesión previa (o sin su peso) lo captura enfermería.
     *
     * @return array{study_id: int, post_weight_kg: string}|null
     */
    private function previousWeight(Study $study): ?array
    {
        $previous = $this->previousNote($study);

        return $previous && $previous->post_weight_kg !== null
            ? ['study_id' => $previous->study_id, 'post_weight_kg' => $previous->post_weight_kg]
            : null;
    }

    private function noteData(HemodialysisNote $note): array
    {
        return [
            ...$note->only(['id', 'version', ...HemodialysisNote::NURSING_FIELDS, ...HemodialysisNote::MEDICAL_FIELDS,
                'interdialytic_gain_kg', 'correction_reason']),
            'state' => $note->state(),
            'state_label' => HemodialysisNote::stateLabel($note->state()),
            'nurse_signed_by' => $note->nurseSigner?->name,
            'nurse_signed_at' => $note->nurse_signed_at?->toIso8601String(),
            'physician_signed_by' => $note->physicianSigner?->name,
            'physician_signed_at' => $note->physician_signed_at?->toIso8601String(),
            'editor' => $note->editor?->name,
            'updated_at' => $note->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Notas previas de una sesión registrada fuera del módulo (interpretaciones, a veces en HTML) como
     * texto plano: se leen e imprimen, nunca se pintan como HTML.
     */
    private function legacyNotes(Study $study): array
    {
        return Interpretation::where('study_id', $study->id)
            ->where('is_current', true)
            ->with(['user:id,name', 'studyType:id,name'])
            ->orderBy('id')
            ->get()
            ->map(fn (Interpretation $i) => [
                'id' => $i->id,
                'type' => $i->studyType?->name,
                'author' => $i->user?->name,
                'status' => $i->status,
                'approved_at' => $i->approved_at?->toIso8601String(),
                'text' => Hemodialysis::legacyText($i->text),
            ])
            ->filter(fn ($r) => $r['text'] !== '')
            ->values()
            ->all();
    }
}

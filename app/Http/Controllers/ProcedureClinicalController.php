<?php

namespace App\Http\Controllers;

use App\Models\AnesthesiaRecord;
use App\Models\AuditLog;
use App\Models\ClinicalNote;
use App\Models\ConsentForm;
use App\Models\NursingKardex;
use App\Models\NursingKardexMed;
use App\Models\NursingRecord;
use App\Models\MaterialEntry;
use App\Models\MaterialStock;
use App\Models\Prescription;
use App\Models\Study;
use App\Models\StudyMaterialConsumption;
use App\Models\SurgicalChecklist;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Documentación clínica del procedimiento (multimodal): anestesia,
 * checklist de cirugía segura, consentimientos y enfermería. Endpoints
 * upsert (autosave-friendly); todo queda en audit_log.
 */
class ProcedureClinicalController extends Controller
{
    /**
     * Estudio por id, solo si el usuario lo atiende (StudyAccess: la regla de la bandeja de Procedimientos).
     * Antes cada ruta tomaba cualquier id: un técnico de otra unidad agregaba diagnósticos o reescribía los
     * insumos (y el inventario) de un estudio ajeno. Los consentimientos ya lo hacen en ConsentFormPolicy.
     */
    private function attendable(int $studyId): Study
    {
        $study = Study::findOrFail($studyId);
        abort_unless(\App\Support\StudyAccess::canAttend(Auth::user(), $study), 403, 'Este estudio no está a su cargo.');

        return $study;
    }

    /** Upsert del registro de anestesia (uno por estudio). */
    public function upsertAnesthesia(Request $request, int $studyId)
    {
        $study = $this->attendable($studyId);

        $validated = $request->validate([
            'asa' => 'nullable|string|max:10',
            'mallampati' => 'nullable|string|max:10',
            'fasting_hours' => 'nullable|numeric|min:0|max:99',
            'pre_assessment' => 'nullable|string',
            'trans_events' => 'nullable|array',
            'aldrete' => 'nullable|array',
            'post_notes' => 'nullable|string',
            'finalize' => 'nullable|boolean',
        ]);

        $record = AnesthesiaRecord::firstOrNew(['study_id' => $study->id]);

        if ($record->finalized_at) {
            return redirect()->back()->withErrors(['error' => 'El registro de anestesia ya está finalizado (inmutable).']);
        }

        // Aldrete: total server-side (5 rubros 0-2; apto para egreso con >= 9).
        $aldrete = $validated['aldrete'] ?? $record->aldrete;
        $aldreteTotal = null;
        if (is_array($aldrete)) {
            $aldreteTotal = (int) collect($aldrete)->only([
                'actividad', 'respiracion', 'circulacion', 'conciencia', 'saturacion',
            ])->sum(fn ($v) => max(0, min(2, (int) $v)));
        }

        $record->fill([
            ...collect($validated)->except(['finalize', 'aldrete'])->all(),
            'aldrete' => $aldrete,
            'aldrete_total' => $aldreteTotal,
            'discharge_fit' => $aldreteTotal !== null ? $aldreteTotal >= 9 : null,
            'anesthesiologist_id' => $record->anesthesiologist_id ?? Auth::id(),
        ]);

        if (! empty($validated['finalize'])) {
            $record->finalized_at = Carbon::now();
            $record->approved_by = Auth::id(); // quien valida el registro
        }

        $record->save();

        if (! empty($validated['finalize'])) {
            // Llaves del payload: SealVerifier::PAYLOAD_KEYS (una sola fuente para sellar y verificar).
            app(\App\Services\DocumentSealService::class)->seal($record, app(\App\Services\SealVerifier::class)->payloadFor($record));
        }

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => ! empty($validated['finalize']) ? 'ANESTHESIA_FINALIZE' : 'ANESTHESIA_SAVE',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => 'Registro de anestesia del estudio #' . $study->id
                . ($aldreteTotal !== null ? " (Aldrete {$aldreteTotal})" : ''),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', ! empty($validated['finalize'])
            ? 'Registro de anestesia finalizado.'
            : 'Registro de anestesia guardado.');
    }

    /** Upsert del checklist de cirugía segura. Cada check guarda quién y cuándo. */
    public function upsertChecklist(Request $request, int $studyId)
    {
        $study = $this->attendable($studyId);

        $validated = $request->validate([
            'phase' => 'required|in:sign_in,time_out,sign_out',
            'items' => 'required|array', // {clave: bool}
        ]);

        $checklist = SurgicalChecklist::firstOrNew(['study_id' => $study->id]);
        $phase = $validated['phase'];
        $current = $checklist->{$phase} ?? [];

        foreach ($validated['items'] as $key => $done) {
            if (! array_key_exists($key, SurgicalChecklist::ITEMS[$phase])) {
                continue; // solo ítems canónicos
            }
            $was = $current[$key]['done'] ?? false;
            if ($done && ! $was) {
                $current[$key] = ['done' => true, 'by' => Auth::user()?->name, 'at' => Carbon::now()->toIso8601String()];
            } elseif (! $done && $was) {
                unset($current[$key]);
            }
        }

        $checklist->{$phase} = $current;

        // Completo cuando los 3 momentos tienen todos sus ítems.
        $allDone = collect(['sign_in', 'time_out', 'sign_out'])->every(function ($p) use ($checklist) {
            $items = $checklist->{$p} ?? [];
            return count($items) === count(SurgicalChecklist::ITEMS[$p]);
        });
        $checklist->completed_at = $allDone ? ($checklist->completed_at ?? Carbon::now()) : null;
        $checklist->save();

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'SURGICAL_CHECKLIST_UPDATE',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Checklist de cirugía segura ({$phase}) del estudio #{$study->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Checklist actualizado.');
    }

    /**
     * Crear consentimiento informado (pendiente de firma). El estudio tiene que estar al alcance del
     * usuario y el tipo, permitido para su perfil (ConsentFormPolicy::create).
     */
    public function storeConsent(Request $request, int $studyId)
    {
        $study = Study::findOrFail($studyId);

        $validated = $request->validate([
            'type' => 'required|in:' . implode(',', array_keys(ConsentForm::TYPES)),
            'content' => 'required|string',
        ]);

        Gate::authorize('create', [ConsentForm::class, $study, $validated['type']]);

        ConsentForm::create([
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'created_by' => Auth::id(),
            'type' => $validated['type'],
            'content' => $validated['content'],
        ]);

        return redirect()->back()->with('success', 'Consentimiento generado (pendiente de firma).');
    }

    /**
     * Marcar consentimiento como firmado (con testigo opcional), desde la pestaña genérica. Antes
     * bastaba con conocer el id: ahora el estudio tiene que estar al alcance del usuario, su perfil
     * tiene que poder editar y firmar ese tipo, y los tipos de módulo (ilustración) no se firman aquí
     * (ConsentFormPolicy::sign).
     */
    public function signConsent(Request $request, int $consentId)
    {
        $consent = ConsentForm::with('study')->findOrFail($consentId);
        Gate::authorize('sign', $consent);

        return $this->markSigned($request, $consent);
    }

    /**
     * La marca de firmado en sí (testigo + bitácora), sin autorizar: cada ruta que la llama ya aplicó
     * su propia autorización (la pestaña genérica arriba; Biopsias en BiopsyController::signConsent).
     */
    public function markSigned(Request $request, ConsentForm $consent)
    {
        if ($consent->signed_at) {
            return redirect()->back()->withErrors(['error' => 'Este consentimiento ya está firmado.']);
        }

        $validated = $request->validate(['witness' => 'nullable|string|max:255']);

        $consent->update(['signed_at' => Carbon::now(), 'witness' => $validated['witness'] ?? null]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'CONSENT_SIGNED',
            'patient_id' => $consent->patient_id,
            'study_id' => $consent->study_id,
            'description' => "Consentimiento '{$consent->type}' firmado" . ($consent->witness ? " (testigo: {$consent->witness})" : ''),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Consentimiento firmado.');
    }

    /**
     * Upsert de la nota quirúrgica ESTRUCTURADA (una por estudio; finalizada
     * = inmutable, patrón anestesia).
     */
    public function upsertSurgicalNote(Request $request, int $studyId)
    {
        $study = $this->attendable($studyId);

        $validated = $request->validate([
            // Equipo quirúrgico como FK a catálogos (hereda de AgendaQX); editable si cambió.
            'surgeon_id' => 'nullable|exists:surgeons,id',
            'assistant_surgeon_id' => 'nullable|exists:surgeons,id',
            'anesthesiologist_id' => 'nullable|exists:anesthesiologists,id',
            'instrumentista_id' => 'nullable|exists:nurses,id',
            'circulante_id' => 'nullable|exists:nurses,id',
            'diagnosis_pre_op' => 'nullable|string|max:255',
            'diagnosis_post_op' => 'nullable|string|max:255',
            'operacion_planeada' => 'nullable|string|max:255',
            'operacion_realizada' => 'nullable|string|max:255',
            // Tiempo Qx: solo override justificado; por defecto se deriva de incisión→cierre.
            'surgery_time' => 'nullable|integer|min:0|max:5000',
            'findings' => 'nullable|string',
            'procedure_description' => 'nullable|string',
            'bleeding_ml' => 'nullable|integer|min:0',
            'pathology_specimens' => 'nullable|string',
            'incidents' => 'nullable|string',
            'plan_postoperatorio' => 'nullable|string',
            'pronostico' => 'nullable|string|max:255',
            'finalize' => 'nullable|boolean',
        ]);

        $note = \App\Models\SurgicalNote::firstOrNew(['study_id' => $study->id]);

        if ($note->finalized_at) {
            return redirect()->back()->withErrors(['error' => 'La nota quirúrgica ya está finalizada (inmutable).']);
        }

        // Conteo de gasas e instrumental: FUENTE ÚNICA = checklist de cirugía segura (Fase 3 / salida).
        $checklist = SurgicalChecklist::where('study_id', $study->id)->first();
        $conteoOk = isset(($checklist->sign_out ?? [])['conteo']);
        $gauzeDerived = $checklist ? ($conteoOk ? 'completo' : 'incompleto') : null;

        $note->fill([
            ...collect($validated)->except('finalize')->all(),
            'gauze_count' => $gauzeDerived,
            'created_by' => $note->created_by ?? Auth::id(),
        ]);

        if (! empty($validated['finalize'])) {
            $note->finalized_at = Carbon::now();
            $note->approved_by = Auth::id(); // quien valida la nota
        }

        $note->save();

        if (! empty($validated['finalize'])) {
            app(\App\Services\DocumentSealService::class)->seal($note, app(\App\Services\SealVerifier::class)->payloadFor($note));
        }

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => ! empty($validated['finalize']) ? 'SURGICAL_NOTE_FINALIZE' : 'SURGICAL_NOTE_SAVE',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Nota quirúrgica del estudio #{$study->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', ! empty($validated['finalize'])
            ? 'Nota quirúrgica finalizada.'
            : 'Nota quirúrgica guardada.');
    }

    /**
     * Sincronizar el consumo REAL de insumos del estudio (persistencia del tab
     * Insumos). Ajusta material_stock de la sucursal por el DELTA y deja rastro
     * en material_entries (negativo = consumo) y audit_log.
     */
    public function syncMaterials(Request $request, int $studyId)
    {
        $study = $this->attendable($studyId);

        $validated = $request->validate([
            'items' => 'present|array',
            'items.*.material_id' => 'required|exists:materials,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
        ]);

        \Illuminate\Support\Facades\DB::transaction(function () use ($study, $validated, $request) {
            $existing = StudyMaterialConsumption::where('study_id', $study->id)
                ->get()->keyBy('material_id');
            $incoming = collect($validated['items'])->keyBy('material_id');

            // Altas/cambios y bajas → delta por material.
            $materialIds = $existing->keys()->merge($incoming->keys())->unique();

            foreach ($materialIds as $materialId) {
                $before = (float) ($existing[$materialId]->quantity ?? 0);
                $after = (float) ($incoming[$materialId]['quantity'] ?? 0);
                $delta = $after - $before; // positivo = se consumió más → baja stock

                if ($after <= 0) {
                    $existing[$materialId]?->delete();
                } else {
                    StudyMaterialConsumption::updateOrCreate(
                        ['study_id' => $study->id, 'material_id' => $materialId],
                        ['quantity' => $after, 'recorded_by' => Auth::id()],
                    );
                }

                if (abs($delta) > 0.001) {
                    // Stock de la sucursal del estudio (no negativo).
                    $stock = MaterialStock::firstOrCreate(
                        ['material_id' => $materialId, 'branch_id' => $study->branch_id],
                        ['quantity' => 0],
                    );
                    $stock->update(['quantity' => max(0, (float) $stock->quantity - $delta)]);

                    // Bitácora de inventario: negativo = consumo en procedimiento.
                    MaterialEntry::create([
                        'material_id' => $materialId,
                        'branch_id' => $study->branch_id,
                        'quantity' => -$delta,
                        'notes' => "Consumo en procedimiento #{$study->id}",
                        'entry_date' => Carbon::now(),
                    ]);
                }
            }

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => 'STUDY_MATERIALS_SYNC',
                'patient_id' => $study->patient_id,
                'study_id' => $study->id,
                'description' => 'Consumo de insumos del estudio #' . $study->id
                    . ' (' . $incoming->count() . ' insumos)',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return redirect()->back()->with('success', 'Consumo de insumos guardado y stock actualizado.');
    }

    /** Agregar diagnóstico CIE al procedimiento (patrón Exclie: código+título). */
    public function storeDiagnosis(Request $request, int $studyId)
    {
        $study = $this->attendable($studyId);
        $validated = $request->validate([
            'cie_code' => 'nullable|string|max:20',
            'cie_title' => 'required|string|max:255',
            'kind' => 'required|in:' . implode(',', array_keys(\App\Models\StudyDiagnosis::KINDS)),
            'is_primary' => 'nullable|boolean',
        ]);

        $study->diagnoses()->create([...$validated, 'created_by' => Auth::id()]);

        return redirect()->back()->with('success', 'Diagnóstico agregado.');
    }

    public function destroyDiagnosis(int $id)
    {
        $diagnosis = \App\Models\StudyDiagnosis::findOrFail($id);
        $this->attendable((int) $diagnosis->study_id);
        $diagnosis->delete();

        return redirect()->back()->with('success', 'Diagnóstico eliminado.');
    }

    /** Asignar cama al paciente del estudio (libera la anterior si la hay). */
    public function assignBed(Request $request, int $studyId)
    {
        $study = $this->attendable($studyId);
        $validated = $request->validate(['bed_id' => 'required|exists:beds,id']);

        $bed = \App\Models\Bed::findOrFail($validated['bed_id']);
        if ($bed->status !== 'disponible') {
            return redirect()->back()->withErrors(['error' => "La cama {$bed->name} no está disponible."]);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($study, $bed) {
            // Liberar cama previa del estudio (si existe).
            $current = $study->currentBedAssignment;
            if ($current) {
                $current->update(['released_at' => Carbon::now()]);
                $current->bed->update(['status' => 'limpieza']);
            }
            \App\Models\BedAssignment::create([
                'bed_id' => $bed->id,
                'study_id' => $study->id,
                'patient_id' => $study->patient_id,
                'assigned_by' => Auth::id(),
                'assigned_at' => Carbon::now(),
            ]);
            $bed->update(['status' => 'ocupada']);
        });

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'BED_ASSIGN',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Cama {$bed->name} asignada al estudio #{$study->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', "Cama {$bed->name} asignada.");
    }

    /** Liberar la cama del estudio (alta de recuperación). */
    public function releaseBed(Request $request, int $studyId)
    {
        $study = $this->attendable($studyId);
        $current = $study->currentBedAssignment;

        if (! $current) {
            return redirect()->back()->withErrors(['error' => 'El estudio no tiene cama asignada.']);
        }

        $current->update(['released_at' => Carbon::now()]);
        $current->bed->update(['status' => 'limpieza']);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'BED_RELEASE',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Cama {$current->bed->name} liberada (estudio #{$study->id})",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Cama liberada (pasa a limpieza).');
    }

    /** Registrar hoja de enfermería del turno. */
    public function storeNursing(Request $request, int $studyId)
    {
        $study = $this->attendable($studyId);

        $validated = $request->validate([
            'shift' => 'nullable|string|max:20',
            'vitals' => 'nullable|array',
            'meds_administered' => 'nullable|array',
            'liquids' => 'nullable|array',
            'scales' => 'nullable|array',
            'observations' => 'nullable|string',
        ]);

        NursingRecord::create([
            ...$validated,
            'study_id' => $study->id,
            'nurse_id' => Auth::id(),
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'NURSING_RECORD',
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'description' => "Hoja de enfermería ({$validated['shift']}) del estudio #{$study->id}",
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Hoja de enfermería registrada.');
    }

    // ── Expediente Quirúrgico: notas NOM-004 por estudio (ingreso/preop/postop/evolución) ──

    /** Tipos de nota del Expediente Quirúrgico editables desde /interpretations. */
    public const EXPEDIENTE_QX_NOTE_TYPES = ['ingreso', 'pre_operatoria', 'post_operatoria', 'evolucion'];

    /**
     * Esquemas de campos por tipo de nota (NOM-004-SSA3-2012). Cada campo:
     * {key, label, type: 'text'|'textarea'|'vitals'}. Dirige el formulario en la UI y la
     * composición del texto canónico que se sella. La evolución NO usa esquema (texto libre).
     */
    public const NOTE_SCHEMAS = [
        // §7.1 Nota de ingreso
        'ingreso' => [
            ['key' => 'signos_vitales', 'label' => 'Signos vitales', 'type' => 'vitals'],
            ['key' => 'padecimiento_actual', 'label' => 'Resumen del interrogatorio / padecimiento actual', 'type' => 'textarea'],
            ['key' => 'exploracion_fisica', 'label' => 'Exploración física y estado mental', 'type' => 'textarea'],
            ['key' => 'estudios', 'label' => 'Resultados de estudios auxiliares', 'type' => 'textarea'],
            ['key' => 'diagnosticos', 'label' => 'Diagnósticos de ingreso', 'type' => 'textarea'],
            ['key' => 'tratamiento', 'label' => 'Plan / tratamiento', 'type' => 'textarea'],
            ['key' => 'pronostico', 'label' => 'Pronóstico', 'type' => 'text'],
        ],
        // §7.2 Nota preoperatoria
        'pre_operatoria' => [
            ['key' => 'diagnostico', 'label' => 'Diagnóstico', 'type' => 'textarea'],
            ['key' => 'plan_quirurgico', 'label' => 'Plan quirúrgico', 'type' => 'textarea'],
            ['key' => 'tipo_intervencion', 'label' => 'Tipo de intervención quirúrgica', 'type' => 'text'],
            ['key' => 'riesgo_quirurgico', 'label' => 'Riesgo quirúrgico (ASA / Goldman)', 'type' => 'text'],
            ['key' => 'cuidados_preoperatorios', 'label' => 'Cuidados y plan terapéutico preoperatorios', 'type' => 'textarea'],
            ['key' => 'pronostico', 'label' => 'Pronóstico', 'type' => 'text'],
        ],
        // §7.2 Nota de evolución (mínimo una por día)
        'evolucion' => [
            ['key' => 'signos_vitales', 'label' => 'Signos vitales', 'type' => 'vitals'],
            ['key' => 'evolucion', 'label' => 'Evolución y actualización del cuadro clínico', 'type' => 'textarea'],
            ['key' => 'estudios', 'label' => 'Resultados relevantes de estudios auxiliares', 'type' => 'textarea'],
            ['key' => 'diagnosticos', 'label' => 'Diagnósticos', 'type' => 'textarea'],
            ['key' => 'tratamiento', 'label' => 'Tratamiento e indicaciones médicas (dosis, vía, periodicidad)', 'type' => 'textarea'],
            ['key' => 'pronostico', 'label' => 'Pronóstico', 'type' => 'text'],
        ],
        // §8.4 Nota postoperatoria (la técnica detallada vive además en "Notas Qx")
        'post_operatoria' => [
            ['key' => 'diagnostico_preoperatorio', 'label' => 'Diagnóstico preoperatorio', 'type' => 'text'],
            ['key' => 'operacion_planeada', 'label' => 'Operación planeada', 'type' => 'text'],
            ['key' => 'operacion_realizada', 'label' => 'Operación realizada', 'type' => 'text'],
            ['key' => 'diagnostico_postoperatorio', 'label' => 'Diagnóstico postoperatorio', 'type' => 'text'],
            ['key' => 'tecnica_quirurgica', 'label' => 'Descripción de la técnica quirúrgica', 'type' => 'textarea'],
            ['key' => 'hallazgos', 'label' => 'Hallazgos transoperatorios', 'type' => 'textarea'],
            ['key' => 'gasas_compresas', 'label' => 'Reporte de gasas y compresas', 'type' => 'text'],
            ['key' => 'sangrado', 'label' => 'Cuantificación de sangrado / transfusiones', 'type' => 'text'],
            ['key' => 'incidentes', 'label' => 'Incidentes y accidentes', 'type' => 'textarea'],
            ['key' => 'plan_postoperatorio', 'label' => 'Plan de manejo postoperatorio', 'type' => 'textarea'],
            ['key' => 'envio_patologia', 'label' => 'Envío de piezas a patología', 'type' => 'text'],
            ['key' => 'pronostico', 'label' => 'Pronóstico', 'type' => 'text'],
        ],
        // Biopsias: nota del procedimiento intervencionista (BiopsyController::saveNote). `operador`
        // e `insumos` los llena el SERVIDOR (radiólogo que firma y consumo real del estudio).
        'procedimiento_biopsia' => [
            ['key' => 'guia', 'label' => 'Guía por imagen', 'type' => 'select', 'options' => \App\Models\BiopsyProcedure::GUIDANCE],
            ['key' => 'tecnica', 'label' => 'Técnica y abordaje', 'type' => 'textarea'],
            ['key' => 'aguja', 'label' => 'Aguja y calibre', 'type' => 'text'],
            ['key' => 'pases', 'label' => 'Número de pases / cilindros', 'type' => 'number'],
            ['key' => 'hallazgos', 'label' => 'Hallazgos', 'type' => 'textarea'],
            ['key' => 'complicaciones', 'label' => 'Complicaciones', 'type' => 'textarea'],
            ['key' => 'indicaciones', 'label' => 'Indicaciones al egreso', 'type' => 'textarea'],
            ['key' => 'operador', 'label' => 'Operador (radiólogo)', 'type' => 'text', 'server' => true],
            ['key' => 'insumos', 'label' => 'Insumos utilizados', 'type' => 'textarea', 'server' => true],
        ],
    ];

    public const VITALS_FIELDS = [
        'ta' => 'TA', 'fc' => 'FC', 'fr' => 'FR', 'temp' => 'Temp', 'spo2' => 'SpO₂', 'peso' => 'Peso', 'talla' => 'Talla',
    ];

    /**
     * Compone el texto canónico (NOM-004) a partir de los campos estructurados. Público y estático:
     * lo reutiliza la nota del procedimiento de Biopsias. `select` imprime la etiqueta de la opción.
     */
    public static function composeNoteContent(string $type, array $structured): string
    {
        $lines = [];
        foreach (self::NOTE_SCHEMAS[$type] ?? [] as $field) {
            $val = $structured[$field['key']] ?? null;
            if ($field['type'] === 'vitals') {
                $parts = [];
                foreach (self::VITALS_FIELDS as $k => $label) {
                    if (! empty($val[$k])) {
                        $parts[] = "{$label} {$val[$k]}";
                    }
                }
                if ($parts) {
                    $lines[] = $field['label'] . ': ' . implode(' · ', $parts);
                }
            } elseif ($field['type'] === 'select' && is_string($val) && $val !== '') {
                $lines[] = $field['label'] . ': ' . ($field['options'][$val] ?? $val);
            } elseif ((is_string($val) || is_int($val) || is_float($val)) && trim((string) $val) !== '') {
                $lines[] = $field['label'] . ': ' . trim((string) $val);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Upsert de una nota clínica NOM-004 ligada al estudio. Las notas con esquema (ingreso/preop/
     * postop) se capturan ESTRUCTURADAS; el `content` se compone server-side para sellar/imprimir.
     * Borrador = edita en sitio; finalizada = nueva versión en el grupo.
     */
    public function storeClinicalNote(Request $request, int $studyId)
    {
        $study = $this->attendable($studyId);

        $validated = $request->validate([
            'type' => 'required|string|in:' . implode(',', self::EXPEDIENTE_QX_NOTE_TYPES),
            'content' => 'nullable|string',
            'structured' => 'nullable|array',
            'note_id' => 'nullable|exists:clinical_notes,id',
        ]);

        $type = $validated['type'];
        $hasSchema = array_key_exists($type, self::NOTE_SCHEMAS);
        $structured = $hasSchema ? ($validated['structured'] ?? []) : null;
        $content = $hasSchema
            ? self::composeNoteContent($type, $structured ?? [])
            : trim((string) ($validated['content'] ?? ''));

        if ($content === '') {
            return redirect()->back()->withErrors(['error' => 'La nota está vacía.']);
        }

        DB::transaction(function () use ($study, $validated, $request, $type, $content, $structured) {
            if (! empty($validated['note_id'])) {
                $existing = ClinicalNote::where('id', $validated['note_id'])
                    ->where('study_id', $study->id)->firstOrFail();

                if ($existing->finalized_at) {
                    // NOM-004: finalizada inmutable → nueva versión en el mismo grupo.
                    $existing->update(['is_current' => null]);
                    ClinicalNote::create([
                        'patient_id' => $study->patient_id,
                        'study_id' => $study->id,
                        'user_id' => Auth::id(),
                        'type' => $existing->type,
                        'content' => $content,
                        'structured' => $structured,
                        'note_group' => $existing->note_group,
                        'is_current' => true,
                        'version' => $existing->version + 1,
                    ]);
                    $action = 'NOTE_NEW_VERSION';
                } else {
                    $existing->update(['content' => $content, 'structured' => $structured, 'user_id' => Auth::id()]);
                    $action = 'NOTE_UPDATE_DRAFT';
                }
            } else {
                ClinicalNote::create([
                    'patient_id' => $study->patient_id,
                    'study_id' => $study->id,
                    'user_id' => Auth::id(),
                    'type' => $type,
                    'content' => $content,
                    'structured' => $structured,
                    'note_group' => (string) Str::uuid(),
                    'is_current' => true,
                    'version' => 1,
                ]);
                $action = 'NOTE_CREATE';
            }

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => $action,
                'patient_id' => $study->patient_id,
                'study_id' => $study->id,
                'description' => "Nota clínica ({$type}) del estudio #{$study->id}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return redirect()->back()->with('success', 'Nota guardada.');
    }

    // ── Kárdex de Enfermería (hoja de administración de medicamentos, formato ISEM) ──

    /** Vías de administración (catálogo para el select del kárdex). */
    public const KARDEX_ROUTES = ['Oral', 'IV', 'IM', 'SC', 'Sublingual', 'Tópica', 'Inhalada', 'Rectal', 'Oftálmica', 'Ótica', 'Nasal'];

    /** Encabezado del kárdex (dieta / fórmula / notas). El resto se deriva del expediente. */
    public function saveKardex(Request $request, int $studyId)
    {
        $study = $this->attendable($studyId);

        $validated = $request->validate([
            'diet' => 'nullable|string|max:255',
            'formula' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
        ]);

        NursingKardex::updateOrCreate(
            ['study_id' => $study->id],
            [...$validated, 'patient_id' => $study->patient_id, 'updated_by' => Auth::id()],
        );

        AuditLog::create([
            'user_id' => Auth::id(), 'action' => 'KARDEX_HEADER_SAVE',
            'patient_id' => $study->patient_id, 'study_id' => $study->id,
            'description' => "Encabezado de kárdex del estudio #{$study->id}",
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Kárdex actualizado.');
    }

    /** Agrega un renglón de medicamento al kárdex (lo crea si no existe). */
    public function addKardexMed(Request $request, int $studyId)
    {
        $study = $this->attendable($studyId);

        $validated = $request->validate([
            'administered_on' => 'nullable|date',
            'medication' => 'required|string|max:255',
            'dose' => 'nullable|string|max:255',
            'frequency' => 'nullable|string|max:100',
            'route' => 'nullable|string|max:100',
            'schedule' => 'nullable|string|max:255',
            'shift_morning' => 'nullable|boolean',
            'shift_evening' => 'nullable|boolean',
            'shift_night' => 'nullable|boolean',
            'observations' => 'nullable|string|max:500',
        ]);

        $kardex = NursingKardex::firstOrCreate(
            ['study_id' => $study->id],
            ['patient_id' => $study->patient_id, 'updated_by' => Auth::id()],
        );

        $kardex->meds()->create([...$validated, 'created_by' => Auth::id()]);

        AuditLog::create([
            'user_id' => Auth::id(), 'action' => 'KARDEX_MED_ADD',
            'patient_id' => $study->patient_id, 'study_id' => $study->id,
            'description' => "Medicamento '{$validated['medication']}' agregado al kárdex del estudio #{$study->id}",
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Medicamento agregado al kárdex.');
    }

    /** Suspende/reactiva un renglón del kárdex (no se borra para conservar trazabilidad). */
    public function toggleKardexMed(int $medId)
    {
        $med = NursingKardexMed::with('kardex')->findOrFail($medId);
        $this->attendable((int) $med->kardex?->study_id);
        $med->update(['suspended' => ! $med->suspended]);

        return redirect()->back()->with('success', $med->suspended ? 'Medicamento suspendido.' : 'Medicamento reactivado.');
    }

    /** Elimina un renglón del kárdex (capturas erróneas). */
    public function destroyKardexMed(int $medId)
    {
        $med = NursingKardexMed::with('kardex')->findOrFail($medId);
        $this->attendable((int) $med->kardex?->study_id);
        $med->delete();

        return redirect()->back()->with('success', 'Renglón eliminado.');
    }

    // ── Expediente Quirúrgico: RECETAS médicas (versionadas NOM-004 + selladas) ──

    /** Upsert de una receta del estudio. Borrador = edita en sitio; finalizada = nueva versión. */
    public function upsertPrescription(Request $request, int $studyId)
    {
        $study = $this->attendable($studyId);

        $validated = $request->validate([
            'diagnosis' => 'nullable|string|max:255',
            'indications' => 'nullable|string',
            'items' => 'present|array|min:1',
            'items.*.medication' => 'required|string|max:255',
            'items.*.presentation' => 'nullable|string|max:255',
            'items.*.dose' => 'nullable|string|max:255',
            'items.*.route' => 'nullable|string|max:100',
            'items.*.frequency' => 'nullable|string|max:255',
            'items.*.duration' => 'nullable|string|max:255',
            'items.*.quantity' => 'nullable|string|max:100',
            'items.*.instructions' => 'nullable|string|max:500',
            'prescription_id' => 'nullable|exists:prescriptions,id',
            'finalize' => 'nullable|boolean',
        ]);

        $finalize = ! empty($validated['finalize']);
        $payloadCols = ['diagnosis', 'indications', 'items'];

        DB::transaction(function () use ($study, $validated, $request, $finalize, $payloadCols) {
            $current = null;
            if (! empty($validated['prescription_id'])) {
                $current = Prescription::where('id', $validated['prescription_id'])
                    ->where('study_id', $study->id)->firstOrFail();
            }

            if ($current && ! $current->finalized_at) {
                // Borrador: edita en sitio.
                $current->fill([
                    'diagnosis' => $validated['diagnosis'] ?? null,
                    'indications' => $validated['indications'] ?? null,
                    'items' => $validated['items'],
                    'user_id' => Auth::id(),
                ]);
                if ($finalize) {
                    $current->finalized_at = Carbon::now();
                    $current->approved_by = Auth::id();
                }
                $current->save();
                $rx = $current;
                $action = $finalize ? 'PRESCRIPTION_FINALIZE' : 'PRESCRIPTION_UPDATE_DRAFT';
            } elseif ($current && $current->finalized_at) {
                // NOM-004: finalizada inmutable → nueva versión en el mismo grupo.
                $current->update(['is_current' => null]);
                $rx = Prescription::create([
                    'patient_id' => $study->patient_id,
                    'study_id' => $study->id,
                    'user_id' => Auth::id(),
                    'diagnosis' => $validated['diagnosis'] ?? null,
                    'indications' => $validated['indications'] ?? null,
                    'items' => $validated['items'],
                    'note_group' => $current->note_group,
                    'is_current' => true,
                    'version' => $current->version + 1,
                    'finalized_at' => $finalize ? Carbon::now() : null,
                    'approved_by' => $finalize ? Auth::id() : null,
                ]);
                $action = $finalize ? 'PRESCRIPTION_FINALIZE' : 'PRESCRIPTION_NEW_VERSION';
            } else {
                $rx = Prescription::create([
                    'patient_id' => $study->patient_id,
                    'study_id' => $study->id,
                    'user_id' => Auth::id(),
                    'diagnosis' => $validated['diagnosis'] ?? null,
                    'indications' => $validated['indications'] ?? null,
                    'items' => $validated['items'],
                    'note_group' => (string) Str::uuid(),
                    'is_current' => true,
                    'version' => 1,
                    'finalized_at' => $finalize ? Carbon::now() : null,
                    'approved_by' => $finalize ? Auth::id() : null,
                ]);
                $action = $finalize ? 'PRESCRIPTION_FINALIZE' : 'PRESCRIPTION_CREATE';
            }

            if ($finalize) {
                app(\App\Services\DocumentSealService::class)->seal($rx, app(\App\Services\SealVerifier::class)->payloadFor($rx));
            }

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => $action,
                'patient_id' => $study->patient_id,
                'study_id' => $study->id,
                'description' => "Receta médica del estudio #{$study->id}",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return redirect()->back()->with('success', $finalize
            ? 'Receta finalizada (inmutable; correcciones crearán una nueva versión).'
            : 'Receta guardada.');
    }
}

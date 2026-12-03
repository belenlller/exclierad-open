<?php

namespace App\Http\Controllers\Informes;

use App\Domain\Informes\DicomReportBuilder;
use App\Domain\Informes\FormSchema;
use App\Enums\StudyStatus;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\FormDefinition;
use App\Models\FormInvite;
use App\Models\FormResponse;
use App\Models\Interpretation;
use App\Models\Study;
use App\Support\Informes\StudyScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;

/**
 * Formularios contestados por estudio: cuestionarios de paciente (103, 106) y plantillas estructuradas
 * por examen (120) con su exportación a DICOM SR. Se ven y contestan en la ventana de interpretación.
 */
class StudyFormController extends Controller
{
    /** Formularios que aplican al estudio y respuestas existentes. */
    public function index(Request $request, Study $study)
    {
        abort_unless(StudyScope::allows($request->user(), $study), 404);
        $typeIds = $study->studyTypes()->pluck('study_types.id');
        $forms = FormDefinition::where('active', true)
            ->where(fn ($q) => $q->whereNull('study_type_id')->orWhereIn('study_type_id', $typeIds))
            ->orderBy('purpose')->orderBy('name')->get();
        $forms->each(function (FormDefinition $f) {
            // Las opciones de los vocabularios viajan resueltas para el formulario.
            $f->fields = collect($f->fields)->map(fn ($fld) => in_array($fld['type'], ['select', 'multiselect'], true)
                ? $fld + ['resolved_options' => FormSchema::optionsFor($fld)] : $fld)->all();
        });
        $responses = FormResponse::with(['definition:id,name,purpose', 'user:id,name'])
            ->where('study_id', $study->id)->latest('id')->get()
            ->map(fn (FormResponse $r) => [
                'id' => $r->id, 'form_definition_id' => $r->form_definition_id, 'study_type_id' => $r->study_type_id,
                'name' => $r->definition?->name, 'purpose' => $r->definition?->purpose, 'data' => $r->data,
                'fields' => $r->fields_snapshot, 'answered_by' => $r->answered_by, 'user' => $r->user?->name,
                'created_at' => $r->created_at?->toIso8601String(),
                'text' => FormSchema::toText($r->fields_snapshot, $r->data),
            ]);

        return response()->json(['forms' => $forms, 'responses' => $responses]);
    }

    public function store(Request $request, Study $study, FormDefinition $form)
    {
        $user = $request->user();
        abort_unless(StudyScope::allows($user, $study), 404);
        abort_unless($form->active, 422, 'El formulario está inactivo.');
        // La plantilla estructurada es parte del reporte: la llena quien redacta el reporte.
        if ($form->purpose === 'estructurada') {
            abort_unless($user->can('escribir-interpretacion'), 403);
        }
        // Matriz 2, renglón 68: los campos libres los llena el personal que edita (no Dependencia, referente ni capturista).
        if ($form->purpose === 'campos') {
            abort_unless($user->can('editar'), 403);
        }
        $data = $request->validate([
            'data' => 'array',
            'study_type_id' => 'nullable|integer',
        ]);
        $typeId = $data['study_type_id'] ?? $form->study_type_id;
        if ($typeId && ! $study->studyTypes()->whereKey($typeId)->exists()) {
            abort(422, 'El servicio no pertenece a este estudio.');
        }
        if ($form->purpose === 'estructurada' && $typeId) {
            $approved = Interpretation::where('study_id', $study->id)->where('study_type_id', $typeId)
                ->where('kind', 'oficial')->where('is_current', true)->where('status', StudyStatus::APROBADO->value)->exists();
            abort_if($approved, 422, 'El reporte de este servicio ya está firmado.');
        }

        $response = FormResponse::create([
            'form_definition_id' => $form->id, 'study_id' => $study->id, 'study_type_id' => $typeId,
            'fields_snapshot' => $form->fields, 'data' => FormSchema::cleanResponse($form->fields, $data['data'] ?? []),
            'user_id' => $user->id, 'answered_by' => 'personal',
        ]);
        $this->audit($request, $study, $response, 'FORM_RESPONSE_SAVED');

        return response()->json(['id' => $response->id, 'text' => FormSchema::toText($response->fields_snapshot, $response->data)], 201);
    }

    /** Enlace para que el paciente conteste en su teléfono (72 h, una sola vez). */
    public function invite(Request $request, Study $study, FormDefinition $form)
    {
        abort_unless(StudyScope::allows($request->user(), $study), 404);
        abort_unless($form->purpose === 'cuestionario' && $form->active, 422, 'Solo los cuestionarios activos se envían al paciente.');
        [$invite, $token] = FormInvite::issue($form, $study, $request->user()->id);
        AuditLog::create([
            'user_id' => $request->user()->id, 'action' => 'FORM_INVITE_ISSUED',
            'description' => "Cuestionario «{$form->name}» enviado al paciente", 'patient_id' => $study->patient_id,
            'study_id' => $study->id, 'model_type' => FormInvite::class, 'model_id' => $invite->id,
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return response()->json(['url' => route('questionnaire.show', $token), 'expires_at' => $invite->expires_at->toIso8601String()]);
    }

    /** Descarga la respuesta como DICOM SR (dcm), armado con xml2dsr de DCMTK. */
    public function sr(Request $request, FormResponse $response)
    {
        abort_unless($response->study && StudyScope::allows($request->user(), $response->study), 404);
        $interpretation = $response->study_type_id ? Interpretation::with('approver')->where('study_id', $response->study_id)
            ->where('study_type_id', $response->study_type_id)->where('kind', 'oficial')->where('is_current', true)->first() : null;
        $dir = storage_path('app/tmp/sr-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($dir);
        try {
            [$file] = app(DicomReportBuilder::class)->structuredReport($response->load('definition', 'study'), $dir, $interpretation);
            $bytes = file_get_contents($file);
        } finally {
            File::deleteDirectory($dir);
        }
        $this->audit($request, $response->study, $response, 'FORM_RESPONSE_SR_EXPORT');

        return response($bytes, 200, [
            'Content-Type' => 'application/dicom',
            'Content-Disposition' => 'attachment; filename="sr-estudio-'.$response->study_id.'-'.$response->id.'.dcm"',
        ]);
    }

    private function audit(Request $request, Study $study, FormResponse $r, string $action): void
    {
        AuditLog::create([
            'user_id' => $request->user()->id, 'action' => $action,
            'description' => 'Formulario «'.($r->definition?->name ?? $r->form_definition_id).'»',
            'patient_id' => $study->patient_id, 'study_id' => $study->id,
            'model_type' => FormResponse::class, 'model_id' => $r->id,
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);
    }
}

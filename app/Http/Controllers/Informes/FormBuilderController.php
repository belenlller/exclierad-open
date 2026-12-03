<?php

namespace App\Http\Controllers\Informes;

use App\Domain\Informes\FormSchema;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\FormDefinition;
use App\Models\FormVocabulary;
use App\Models\StudyType;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Generador de formularios (cédula 138 y 139): vistas definidas por el usuario con texto, número,
 * cálculo, vocabularios propios y mapas anatómicos. De aquí salen los cuestionarios de paciente
 * (103) y las plantillas estructuradas por examen (120). Lo administra quien gestiona catálogos.
 */
class FormBuilderController extends Controller
{
    public function index()
    {
        return Inertia::render('Informes/Formularios', [
            'forms' => FormDefinition::with('studyType:id,name')->orderBy('purpose')->orderBy('name')->get(),
            'vocabularies' => FormVocabulary::orderBy('name')->get(),
            'studyTypes' => StudyType::where('active', true)->orderBy('name')->get(['id', 'name']),
            'types' => FormSchema::TYPES,
            'maps' => FormSchema::MAPS,
            'purposes' => FormDefinition::PURPOSES,
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $form = FormDefinition::create($data + ['created_by' => $request->user()->id]);
        $this->audit($request, 'FORM_DEFINITION_CREATED', $form);

        return back()->with('success', 'Formulario guardado.');
    }

    public function update(Request $request, FormDefinition $form)
    {
        $form->update($this->validated($request));
        $this->audit($request, 'FORM_DEFINITION_UPDATED', $form);

        return back()->with('success', 'Formulario actualizado. Las respuestas anteriores conservan sus campos originales.');
    }

    public function storeVocabulary(Request $request)
    {
        $data = $request->validate([
            'id' => 'nullable|integer|exists:form_vocabularies,id',
            'name' => 'required|string|max:191',
            'coding_scheme' => ['nullable', 'string', 'max:16', 'regex:/^[A-Z0-9_]+$/'],
            'items' => 'required|array|min:1|max:500',
            'items.*.code' => 'required|string|max:16',
            'items.*.label' => 'required|string|max:191',
        ], ['coding_scheme.regex' => 'El designador usa mayúsculas, números y guion bajo (ej. 99HOSP).']);
        $codes = array_column($data['items'], 'code');
        if (count($codes) !== count(array_unique($codes))) {
            return back()->withErrors(['items' => 'Hay códigos repetidos en el vocabulario.']);
        }
        $payload = ['name' => $data['name'], 'coding_scheme' => $data['coding_scheme'] ?: '99LOCAL', 'items' => array_values($data['items'])];
        if (! empty($data['id'])) {
            FormVocabulary::whereKey($data['id'])->firstOrFail()->update($payload);
        } else {
            FormVocabulary::create($payload + ['created_by' => $request->user()->id]);
        }

        return back()->with('success', 'Vocabulario guardado.');
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:191',
            'purpose' => 'required|in:'.implode(',', array_keys(FormDefinition::PURPOSES)),
            'study_type_id' => 'nullable|integer|exists:study_types,id',
            'active' => 'boolean',
            'fields' => 'required|array|max:100',
        ]);
        $data['fields'] = FormSchema::normalizeFields($data['fields']);
        $data['active'] = $data['active'] ?? true;

        return $data;
    }

    private function audit(Request $request, string $action, FormDefinition $form): void
    {
        AuditLog::create([
            'user_id' => $request->user()->id, 'action' => $action,
            'description' => "Formulario «{$form->name}» ({$form->purpose})",
            'model_type' => FormDefinition::class, 'model_id' => $form->id,
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);
    }
}

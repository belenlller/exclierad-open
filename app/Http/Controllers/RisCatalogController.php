<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ConsentForm;
use App\Models\Equipment;
use App\Models\StudyProtocol;
use App\Models\StudyType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Catálogos del flujo RIS (cédula 89, 98 y 108): protocolo por tipo de estudio (preparación, técnica,
 * contraste, consentimiento, pasos del técnico y copias de etiqueta) y qué tipos de estudio hace cada sala.
 * Los protocolos no se borran: se desactivan. Cada cambio queda en la bitácora.
 */
class RisCatalogController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('CatalogosRis', [
            'protocols' => StudyProtocol::with('studyType:id,name')->orderBy('name')->get(),
            'studyTypes' => StudyType::where('active', true)->with('modality:id,code')->orderBy('name')->get(['id', 'name', 'modality_id']),
            'rooms' => Equipment::active()->with(['modality:id,code', 'branch:id,name', 'studyTypes:study_types.id'])
                ->orderBy('branch_id')->orderBy('sort_order')->get()
                ->map(fn (Equipment $e) => [
                    'id' => $e->id,
                    'title' => $e->code ?: $e->name,
                    'branch' => $e->branch?->name,
                    'modality' => $e->modality?->code,
                    'modality_id' => $e->modality_id,
                    'study_type_ids' => $e->studyTypes->pluck('id'),
                ]),
            'consentTypes' => collect(ConsentForm::TYPES)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'canRooms' => $request->user()->can('gestionar-dicom'),
        ]);
    }

    public function storeProtocol(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);
        $protocol = StudyProtocol::create($data);
        $this->audit($request, 'STUDY_PROTOCOL_CREATE', "Protocolo creado: {$protocol->name}", $protocol->id);

        return back()->with('success', 'Protocolo guardado.');
    }

    public function updateProtocol(Request $request, StudyProtocol $protocol): RedirectResponse
    {
        $data = $this->validated($request, $protocol);
        $before = $protocol->only(array_keys($data));
        $protocol->update($data);
        $this->audit($request, 'STUDY_PROTOCOL_UPDATE', "Protocolo actualizado: {$protocol->name}", $protocol->id, $before);

        return back()->with('success', 'Protocolo actualizado.');
    }

    /** Tipos de estudio que hace la sala; vacío = todos los de su modalidad. */
    public function syncRoom(Request $request, Equipment $equipment): RedirectResponse
    {
        $data = $request->validate([
            'study_type_ids' => 'present|array',
            'study_type_ids.*' => 'integer|exists:study_types,id',
        ]);
        $before = $equipment->studyTypes()->pluck('study_types.id')->all();
        $equipment->studyTypes()->sync($data['study_type_ids']);
        $this->audit($request, 'EQUIPMENT_STUDY_TYPES', 'Estudios de la sala '.($equipment->code ?: $equipment->name).' actualizados',
            $equipment->id, ['study_type_ids' => $before], Equipment::class);

        return back()->with('success', 'Sala actualizada.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?StudyProtocol $protocol): array
    {
        $data = $request->validate([
            'study_type_id' => ['required', 'integer', 'exists:study_types,id',
                Rule::unique('study_protocols', 'study_type_id')->ignore($protocol?->id)],
            'name' => 'required|string|max:150',
            'preparation' => 'nullable|string|max:5000',
            'technique' => 'nullable|string|max:5000',
            'requires_contrast' => 'boolean',
            'consent_type' => ['nullable', Rule::in(array_keys(ConsentForm::TYPES))],
            'consent_text' => 'nullable|string|max:20000',
            'steps' => 'nullable|array|max:30',
            'steps.*' => 'nullable|string|max:255',
            'label_copies' => 'nullable|integer|min:1|max:10',
            'active' => 'boolean',
        ], ['study_type_id.unique' => 'Ese tipo de estudio ya tiene protocolo: edítalo.']);
        $data['steps'] = array_values(array_filter(array_map(fn ($s) => trim((string) $s), $data['steps'] ?? []), fn ($s) => $s !== ''));
        $data['label_copies'] = $data['label_copies'] ?? 1;

        return $data;
    }

    private function audit(Request $request, string $action, string $description, int $modelId, array $old = [], string $model = StudyProtocol::class): void
    {
        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'model_type' => $model,
            'model_id' => $modelId,
            'description' => $description,
            'old_values' => $old ?: null,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}

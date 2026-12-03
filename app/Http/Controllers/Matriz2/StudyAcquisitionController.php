<?php

namespace App\Http\Controllers\Matriz2;

use App\Domain\Matriz2\AcquisitionImporter;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Study;
use App\Models\StudyAcquisition;
use App\Models\StudyMaterialConsumption;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Matriz 2, renglones 47 y 48: documentación de la adquisición del estudio (a mano o importada de la modalidad),
 * mediciones que manda la modalidad y materiales consumidos (inventario e insumos del MPPS). Leer: quien ve el
 * estudio. Capturar o importar: quien opera la lista de trabajo (técnico, recepción, administración).
 */
class StudyAcquisitionController extends Controller
{
    public function show(Request $request, Study $study): JsonResponse
    {
        $this->authorize('view', $study);

        return response()->json($this->payload($study), 200, ['Cache-Control' => 'no-store']);
    }

    public function update(Request $request, Study $study): JsonResponse
    {
        $this->authorize('update', $study); // escritura: el acceso temporal solo deja ver (StudyPolicy::update)
        $rules = collect(StudyAcquisition::FIELDS)->map(fn ($l, $k) => ['nullable', 'string', $k === 'notes' ? 'max:2000' : ($k === 'mr_sequences' ? 'max:500' : 'max:255')])->all();
        $data = $request->validate($rules + [
            // Renglón 53: región corporal en el mapa anatómico.
            'body_map' => ['nullable', \Illuminate\Validation\Rule::in(['cuerpo', 'mama', 'pie', 'mano'])],
            'body_marks' => ['nullable', 'array', 'max:20'],
            'body_marks.*.x' => ['required', 'numeric', 'between:0,1'],
            'body_marks.*.y' => ['required', 'numeric', 'between:0,1'],
            'body_marks.*.text' => ['nullable', 'string', 'max:300'],
        ]);
        $acq = StudyAcquisition::firstOrNew(['study_id' => $study->id]);
        $body = array_intersect_key($data, array_flip(['body_map', 'body_marks']));
        $data = array_diff_key($data, $body);
        $acq->fill(array_map(fn ($v) => $v === null ? null : trim($v), $data));
        if (array_key_exists('body_marks', $body)) {
            $acq->body_map = $body['body_map'] ?? 'cuerpo';
            $acq->body_marks = collect($body['body_marks'] ?? [])->map(fn ($m) => ['x' => (float) $m['x'], 'y' => (float) $m['y'], 'text' => trim((string) ($m['text'] ?? ''))])->values()->all();
        }
        $acq->source = $acq->exists ? $acq->source : 'manual';
        $acq->updated_by = $request->user()->id;
        $acq->save();
        AuditLog::create([
            'user_id' => $request->user()->id, 'action' => 'STUDY_ACQUISITION_UPDATED', 'study_id' => $study->id, 'patient_id' => $study->patient_id,
            'description' => 'Datos de la adquisición capturados.', 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return response()->json($this->payload($study));
    }

    public function import(Request $request, Study $study, AcquisitionImporter $importer): JsonResponse
    {
        $this->authorize('update', $study); // escritura: el acceso temporal solo deja ver (StudyPolicy::update)
        $result = $importer->fromPacs($study, $request->user()->id);
        if ($result['imported']) {
            AuditLog::create([
                'user_id' => $request->user()->id, 'action' => 'STUDY_ACQUISITION_IMPORTED', 'study_id' => $study->id, 'patient_id' => $study->patient_id,
                'description' => $result['message'], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            ]);
        }

        return response()->json(['result' => $result] + $this->payload($study));
    }

    /** @return array<string, mixed> */
    private function payload(Study $study): array
    {
        $acq = StudyAcquisition::where('study_id', $study->id)->first();

        return [
            'fields' => collect(StudyAcquisition::FIELDS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label, 'value' => $acq?->{$key}])->values(),
            'measurements' => $acq?->measurements ?? [],
            'supplies' => $acq?->supplies ?? [],
            'source' => $acq?->source,
            'imported_at' => $acq?->imported_at?->toIso8601String(),
            // Renglón 48: lo consumido según inventario (nombre, cantidad y unidad).
            'materials' => StudyMaterialConsumption::with('material:id,name,measure_unit')->where('study_id', $study->id)->get()
                ->map(fn ($c) => ['name' => $c->material?->name, 'quantity' => (float) $c->quantity, 'unit' => $c->material?->measure_unit])->values(),
            'has_images' => $study->pacsUids() !== [],
            // Renglón 53: región corporal; sin marcas propias, la que se deduce del estudio (no se guarda sola).
            'body' => $acq?->body_marks
                ? ['map' => $acq->body_map ?? 'cuerpo', 'marks' => $acq->body_marks, 'suggested' => false]
                : (($g = \App\Domain\Matriz2\BodyRegion::guess($study->studyTypes()->pluck('name')->implode(' '), (string) $acq?->body_part))
                    ? $g + ['suggested' => true] : ['map' => 'cuerpo', 'marks' => [], 'suggested' => false]),
        ];
    }
}

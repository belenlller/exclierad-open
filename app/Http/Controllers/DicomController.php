<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Equipment;
use App\Models\Modality;
use App\Models\Setting;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Configuración DICOM / Modality Worklist (MWL). Pantalla propia del sistema (NO la web de
 * Orthanc): el RIS escribe la worklist que sirve `wlmscpfs` de DCMTK (rad:mwl-scp) y recibe el MPPS
 * (rad:mpps-scp); cada equipo es un nodo DICOM con su AE Title. Ver docs/DICOM_MWL_MPPS.md.
 */
class DicomController extends Controller
{
    public function index()
    {
        // Todas las unidades del centro, cada una con su servidor MWL y sus equipos.
        $cols = ['id', 'name', 'address', 'dicom_aet', 'dicom_host', 'dicom_port', 'dicom_notes'];
        $branches = Branch::orderBy('name')->get($cols);
        $branchIds = $branches->pluck('id');

        $equipment = Equipment::with('modality:id,code,name')
            ->whereIn('branch_id', $branchIds)
            ->orderBy('branch_id')->orderBy('sort_order')
            ->get(['id', 'branch_id', 'modality_id', 'name', 'manufacturer', 'model',
                'ae_title', 'station_name', 'serial_number', 'ip_address', 'dicom_port', 'dicom_enabled', 'mwl_enabled', 'active']);

        $modalities = Modality::orderBy('code')->get(['id', 'code', 'name']);

        return Inertia::render('DicomConfig', [
            'branches' => $branches,
            'equipment' => $equipment,
            'modalities' => $modalities,
            // Servicios DICOM propios (docs/DICOM_MWL_MPPS.md): si están encendidos y lo último que pasó.
            'services' => $this->services($branchIds),
            // Tab "Conexión PACS": configuración del agente Orthanc + notas/planes de integración.
            'pacs' => [
                'config' => Setting::get('pacs_config', [
                    'orthanc_url' => '', 'dicomweb_url' => '', 'ae_title' => '', 'port' => 4242,
                ]),
                'notes' => Setting::get('pacs_notes', ''),
            ],
        ]);
    }

    /**
     * Estado de la Modality Worklist y del receptor MPPS, y los últimos procedimientos publicados (solo
     * folio, AccessionNumber, modalidad, estación y estado: sin nombre del paciente).
     */
    private function services($branchIds): array
    {
        $recent = \App\Models\DicomWorklistEntry::query()
            ->whereIn('study_id', \App\Models\Study::whereIn('branch_id', $branchIds)->select('id'))
            ->with(['mppsSteps' => fn ($q) => $q->latest('id')])
            ->latest('updated_at')->limit(15)
            ->get()
            ->map(fn ($e) => [
                'id' => $e->id,
                'study_id' => $e->study_id,
                'accession_number' => $e->accession_number,
                'modality' => $e->dicom_modality,
                'stations' => $e->station_aets,
                'mwl_aet' => $e->mwl_aet,
                'status' => $e->status,
                'status_reason' => $e->status_reason,
                'mpps' => $e->mppsSteps->first()?->status,
                'updated_at' => $e->updated_at?->toIso8601String(),
            ]);

        return [
            'mwl' => [
                'enabled' => (bool) config('dicom.mwl.enabled'),
                'aet' => (string) config('dicom.mwl.aet'),
                'port' => (int) config('dicom.mwl.port'),
                'publish_scheduled' => (bool) config('dicom.mwl.publish_scheduled'),
            ],
            'mpps' => ['aet' => (string) config('dicom.mpps.aet'), 'port' => (int) config('dicom.mpps.port')],
            'recent' => $recent,
        ];
    }

    /**
     * Guarda la configuración del agente PACS (Orthanc) y las notas/planes de integración.
     * No es un PACS propio: aquí se registra cómo Orthanc alimenta los DICOM y el plan
     * paciente↔imagen para no perder el contexto de la futura integración (site IDs).
     */
    public function savePacs(Request $request)
    {
        $validated = $request->validate([
            'orthanc_url' => 'nullable|string|max:255',
            'dicomweb_url' => 'nullable|string|max:255',
            'ae_title' => 'nullable|string|max:16',
            'port' => 'nullable|integer|min:1|max:65535',
            'notes' => 'nullable|string|max:5000',
        ]);

        Setting::set('pacs_config', [
            'orthanc_url' => $validated['orthanc_url'] ?? '',
            'dicomweb_url' => $validated['dicomweb_url'] ?? '',
            'ae_title' => $validated['ae_title'] ?? '',
            'port' => $validated['port'] ?? 4242,
        ]);
        Setting::set('pacs_notes', $validated['notes'] ?? '');

        return back()->with('success', 'Conexión PACS actualizada.');
    }

    public function updateEquipment(Request $request, Equipment $equipment)
    {
        $validated = $request->validate([
            'manufacturer' => 'nullable|string|max:255',
            'model' => 'nullable|string|max:255',
            'ae_title' => 'nullable|string|max:16',
            // Identidad del equipo para el ligado PACS sin código de sede (con modalidad, fabricante y modelo).
            'station_name' => 'nullable|string|max:64',
            'serial_number' => 'nullable|string|max:64',
            'ip_address' => 'nullable|string|max:45',
            'dicom_port' => 'nullable|integer|min:1|max:65535',
            'dicom_enabled' => 'boolean',
            'mwl_enabled' => 'boolean',
            'modality_id' => 'nullable|exists:modalities,id',
        ]);
        $equipment->update($validated);

        return back()->with('success', "Equipo {$equipment->name} actualizado.");
    }

    public function storeEquipment(Request $request)
    {
        $validated = $request->validate([
            'branch_id' => 'required|exists:branches,id',
            'modality_id' => 'required|exists:modalities,id',
            'name' => 'required|string|max:255',
            'manufacturer' => 'nullable|string|max:255',
            'model' => 'nullable|string|max:255',
        ]);

        // Coloca el nuevo equipo al final de su sucursal.
        $maxSort = (int) Equipment::where('branch_id', $validated['branch_id'])->max('sort_order');

        $equipment = Equipment::create([
            'branch_id' => $validated['branch_id'],
            'modality_id' => $validated['modality_id'],
            'name' => $validated['name'],
            'code' => $validated['name'],
            'manufacturer' => $validated['manufacturer'] ?? null,
            'model' => $validated['model'] ?? null,
            'dicom_port' => 104,
            'dicom_enabled' => true,
            'mwl_enabled' => true,
            'capacity' => 1,
            'sort_order' => $maxSort + 10,
            'active' => true,
        ]);

        return back()->with('success', "Equipo {$equipment->name} agregado.");
    }

    public function destroyEquipment(Equipment $equipment)
    {
        // No se puede borrar un equipo con estudios asociados (FK / historial clínico).
        if ($equipment->studies()->exists()) {
            return back()->with('error', "No se puede borrar {$equipment->name}: tiene estudios asociados. Reasígnalos primero.");
        }

        $name = $equipment->name;
        try {
            $equipment->delete();
        } catch (\Illuminate\Database\QueryException $e) {
            return back()->with('error', "No se puede borrar {$name}: está en uso (agenda u otro registro). Reasígnalo primero.");
        }

        return back()->with('success', "Equipo {$name} eliminado.");
    }

    public function updateBranch(Request $request, Branch $branch)
    {
        $validated = $request->validate([
            'dicom_aet' => 'nullable|string|max:16',
            'dicom_host' => 'nullable|string|max:255',
            'dicom_port' => 'nullable|integer|min:1|max:65535',
            'dicom_notes' => 'nullable|string|max:2000',
        ]);
        $branch->update($validated);

        return back()->with('success', 'Configuración del servidor MWL actualizada.');
    }
}

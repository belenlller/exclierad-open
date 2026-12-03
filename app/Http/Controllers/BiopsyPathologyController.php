<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsBiopsyStudy;
use App\Models\BiopsyProcedure;
use App\Models\BiopsySpecimen;
use App\Models\ClinicalFile;
use App\Models\PathologyLab;
use App\Models\PathologyResult;
use App\Models\PathologyShipment;
use App\Models\Study;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Biopsias — logística de patología (pasos 5 y 6): envío de muestras con su hoja, acuse de
 * recepción del laboratorio y captura del resultado histopatológico (con PDF opcional, que se
 * guarda como adjunto del expediente: clinical_files tipo 'patologia').
 */
class BiopsyPathologyController extends Controller
{
    use GuardsBiopsyStudy;

    /** Envía a patología las muestras aún no enviadas (todas, o las elegidas). */
    public function storeShipment(Request $request, Study $study): RedirectResponse
    {
        $this->guardStudy($request, $study);
        $procedure = $study->biopsyProcedure;
        if (! $procedure) {
            return back()->withErrors(['error' => 'El caso no tiene muestras registradas.']);
        }

        $data = $request->validate([
            'pathology_lab_id' => ['required', Rule::exists('pathology_labs', 'id')->where('active', true)],
            'specimen_ids' => 'nullable|array',
            'specimen_ids.*' => 'integer',
            'courier' => 'nullable|string|max:150',
            'notes' => 'nullable|string|max:255',
            'sent_at' => 'nullable|date|before_or_equal:now',
        ]);

        $pending = BiopsySpecimen::where('biopsy_procedure_id', $procedure->id)->whereNull('pathology_shipment_id')->active()
            ->when(! empty($data['specimen_ids']), fn ($q) => $q->whereIn('id', $data['specimen_ids']))
            ->get();
        if ($pending->isEmpty()) {
            return back()->withErrors(['error' => 'No hay muestras pendientes de envío.']);
        }

        $shipment = DB::transaction(function () use ($procedure, $pending, $data) {
            $shipment = PathologyShipment::create([
                'biopsy_procedure_id' => $procedure->id,
                'pathology_lab_id' => $data['pathology_lab_id'],
                'folio' => BiopsyProcedure::nextFolio(PathologyShipment::class, 'ENV'),
                'sent_at' => $data['sent_at'] ?? Carbon::now(),
                'sent_by' => Auth::id(),
                'courier' => $data['courier'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);
            BiopsySpecimen::whereIn('id', $pending->pluck('id'))->update(['pathology_shipment_id' => $shipment->id]);

            return $shipment;
        });

        $lab = PathologyLab::find($data['pathology_lab_id']);
        $this->audit($request, $study, 'BIOPSY_SHIPMENT', "Envío {$shipment->folio} a {$lab?->name}: "
            .$pending->pluck('code')->implode(', '));

        $this->syncStudyStatus($request, $procedure);

        return back()->with('success', "Envío {$shipment->folio} registrado ({$pending->count()} muestras).");
    }

    /** Acuse de recepción del laboratorio. */
    public function registerReception(Request $request, PathologyShipment $shipment): RedirectResponse
    {
        $study = $shipment->procedure->study;
        $this->guardStudy($request, $study);
        if ($shipment->received_at) {
            return back()->withErrors(['error' => 'La recepción de este envío ya está registrada.']);
        }

        $data = $request->validate([
            'received_by_name' => 'required|string|max:150',
            'received_at' => 'nullable|date|before_or_equal:now',
        ]);
        $receivedAt = isset($data['received_at']) ? Carbon::parse($data['received_at']) : Carbon::now();
        if ($receivedAt->lt($shipment->sent_at)) {
            return back()->withErrors(['received_at' => 'La recepción no puede ser anterior al envío.']);
        }

        $shipment->update([
            'received_at' => $receivedAt,
            'received_by_name' => $data['received_by_name'],
            'reception_registered_by' => Auth::id(),
        ]);

        $this->audit($request, $study, 'BIOPSY_SHIPMENT_RECEIVED', "Envío {$shipment->folio} recibido por {$data['received_by_name']}");

        return back()->with('success', 'Recepción del laboratorio registrada.');
    }

    /**
     * Resultado histopatológico. No se edita: capturar otro (adenda o corrección) crea la versión
     * siguiente y la anterior queda con is_current = NULL.
     */
    public function storeResult(Request $request, Study $study): RedirectResponse
    {
        $this->guardStudy($request, $study);
        $procedure = $study->biopsyProcedure;
        if (! $procedure || ! $procedure->shipments()->exists()) {
            return back()->withErrors(['error' => 'Primero registra el envío de las muestras a patología.']);
        }

        $data = $request->validate([
            'diagnosis' => 'required|string|max:5000',
            'category' => ['required', Rule::in(array_keys(PathologyResult::CATEGORIES))],
            'pathologist_name' => 'required|string|max:150',
            'lab_report_number' => 'nullable|string|max:50',
            'reported_on' => 'required|date|before_or_equal:today',
            'pathology_shipment_id' => ['nullable', Rule::exists('pathology_shipments', 'id')->where('biopsy_procedure_id', $procedure->id)],
            'file' => 'nullable|file|mimes:pdf|max:10240',
        ]);

        if ($request->hasFile('file')) {
            // Demo público: cuota diaria por cuenta, IP e instalación; reserva de disco para todos.
            \App\Support\UploadQuota::consume($request->user(), \App\Support\UploadQuota::ARCHIVOS, (int) $request->file('file')->getSize());
        }
        $result = DB::transaction(function () use ($request, $study, $procedure, $data) {
            $fileId = null;
            if ($request->hasFile('file')) {
                $path = $request->file('file')->store("expedientes/{$study->patient_id}/patologia", config('filesystems.uploads_disk'));
                $fileId = ClinicalFile::create([
                    'patient_id' => $study->patient_id,
                    'study_id' => $study->id,
                    'uploaded_by' => Auth::id(),
                    'kind' => 'patologia',
                    'title' => "Reporte de patología {$procedure->folio}",
                    'file_path' => $path,
                    'mime' => $request->file('file')->getClientMimeType(),
                    'size' => $request->file('file')->getSize(),
                ])->id;
            }

            $previous = PathologyResult::where('biopsy_procedure_id', $procedure->id)->where('is_current', true)->lockForUpdate()->first();
            $previous?->update(['is_current' => null]);

            return PathologyResult::create([
                ...collect($data)->except('file')->all(),
                'pathology_shipment_id' => $data['pathology_shipment_id'] ?? $procedure->shipments()->latest('sent_at')->value('id'),
                'biopsy_procedure_id' => $procedure->id,
                'received_at' => Carbon::now(),
                'clinical_file_id' => $fileId ?? $previous?->clinical_file_id,
                'recorded_by' => Auth::id(),
                'is_current' => true,
                'version' => ($previous?->version ?? 0) + 1,
            ]);
        });

        $this->audit($request, $study, 'BIOPSY_RESULT', "Resultado histopatológico {$procedure->folio} v{$result->version}: "
            .PathologyResult::CATEGORIES[$result->category]);

        $this->syncStudyStatus($request, $procedure);

        return back()->with('success', $result->version > 1
            ? "Resultado corregido (versión {$result->version}); la correlación debe firmarse de nuevo."
            : 'Resultado histopatológico registrado.');
    }

    /** PDF del reporte del laboratorio, con bitácora de acceso a PHI. */
    public function resultFile(Request $request, PathologyResult $result)
    {
        $study = $result->procedure->study;
        $this->guardStudy($request, $study);
        $file = $result->file;
        abort_unless($file, 404);

        $this->audit($request, $study, 'CLINICAL_FILE_VIEW', "Reporte de patología '{$file->title}' consultado");

        $disk = Storage::disk(config('filesystems.uploads_disk'));

        return response()->streamDownload(
            fn () => print($disk->get($file->file_path)),
            basename($file->file_path),
            ['Content-Type' => $file->mime ?? 'application/pdf'],
        );
    }
}

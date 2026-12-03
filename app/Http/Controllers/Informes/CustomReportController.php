<?php

namespace App\Http\Controllers\Informes;

use App\Domain\Informes\ReportBuilder;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CustomReport;
use App\Models\Modality;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Creador de reportes personalizados, en español y dentro del sistema (cédula 131). */
class CustomReportController extends Controller
{
    public function index(Request $request)
    {
        $uid = $request->user()->id;

        return Inertia::render('Informes/ReportesPersonalizados', [
            'saved' => CustomReport::with('user:id,name')->where(fn ($q) => $q->where('user_id', $uid)->orWhere('is_public', true))
                ->orderBy('name')->get(),
            'sources' => ReportBuilder::SOURCES,
            'columns' => ReportBuilder::COLUMNS,
            'groupable' => ReportBuilder::GROUPABLE,
            'modalities' => Modality::orderBy('name')->get(['id', 'name', 'code']),
            'radiologists' => User::whereIn('role', [UserRole::MEDICO, UserRole::RADIOLOGO_MAESTRO])->orderBy('name')->get(['id', 'name']),
            'statuses' => collect(StudyStatus::cases())->map(fn ($s) => ['value' => $s->value, 'label' => $s->label()])->values(),
        ]);
    }

    public function run(Request $request, ReportBuilder $builder)
    {
        $data = $request->validate(['definition' => 'required|array']);
        $result = $builder->run($data['definition'], $request->user());
        $this->audit($request, 'CUSTOM_REPORT_RUN', $result['total']);

        return response()->json($result);
    }

    public function export(Request $request, ReportBuilder $builder)
    {
        $data = $request->validate(['definition' => 'required|array', 'name' => 'nullable|string|max:120']);
        $result = $builder->run($data['definition'], $request->user());
        $this->audit($request, 'CUSTOM_REPORT_EXPORT', $result['total']);
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, "\u{FEFF}"); // BOM para que Excel lea los acentos
        fputcsv($fh, $result['headers']);
        foreach ($result['rows'] as $row) {
            // Neutraliza fórmulas al abrir en hoja de cálculo (también tras tabulador o retorno: Excel y LibreOffice
            // los saltan; revisión de seguridad 2.0, M6).
            fputcsv($fh, array_map(fn ($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'".$v : $v, $row));
        }
        rewind($fh);
        $csv = stream_get_contents($fh);
        $name = preg_replace('/[^A-Za-z0-9_-]+/', '-', $data['name'] ?? 'reporte') ?: 'reporte';

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"{$name}.csv\""]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'id' => 'nullable|integer',
            'name' => 'required|string|max:191',
            'is_public' => 'boolean',
            'definition' => 'required|array',
        ]);
        $payload = ['name' => $data['name'], 'is_public' => $data['is_public'] ?? false,
            'definition' => ReportBuilder::validateDefinition($data['definition'])];
        if (! empty($data['id'])) {
            $report = CustomReport::findOrFail($data['id']);
            abort_unless($report->user_id === $request->user()->id, 403, 'Solo quien creó el reporte lo modifica.');
            $report->update($payload);
        } else {
            CustomReport::create($payload + ['user_id' => $request->user()->id]);
        }

        return back()->with('success', 'Reporte guardado.');
    }

    public function destroy(Request $request, CustomReport $report)
    {
        abort_unless($report->user_id === $request->user()->id, 403, 'Solo quien creó el reporte lo borra.');
        $report->delete();

        return back()->with('success', 'Reporte eliminado.');
    }

    private function audit(Request $request, string $action, int $rows): void
    {
        AuditLog::create(['user_id' => $request->user()->id, 'action' => $action,
            'new_values' => ['rows' => $rows], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
    }
}

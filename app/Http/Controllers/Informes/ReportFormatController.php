<?php

namespace App\Http\Controllers\Informes;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\Informes\ReportFormat;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Formato del informe impreso (matriz 2, renglón 69): lo edita quien gestiona catálogos. */
class ReportFormatController extends Controller
{
    public function edit()
    {
        return Inertia::render('Informes/Formato', [
            'format' => ReportFormat::get(),
            'defaults' => ReportFormat::DEFAULTS,
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate(ReportFormat::rules());
        $before = ReportFormat::get();
        ReportFormat::save($data);
        AuditLog::create([
            'user_id' => $request->user()->id, 'action' => 'REPORT_FORMAT_UPDATED',
            'description' => 'Formato del informe impreso actualizado',
            'old_values' => $before, 'new_values' => ReportFormat::get(),
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', 'Formato del informe guardado.');
    }
}

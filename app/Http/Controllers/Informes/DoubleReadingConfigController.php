<?php

namespace App\Http\Controllers\Informes;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\StudyType;
use Illuminate\Http\Request;

/** Qué servicios exigen doble lectura (cédula 127). Lo decide quien gestiona catálogos. */
class DoubleReadingConfigController extends Controller
{
    public function update(Request $request)
    {
        $data = $request->validate(['study_type_id' => 'required|integer|exists:study_types,id', 'enabled' => 'required|boolean']);
        $type = StudyType::findOrFail($data['study_type_id']);
        $type->update(['double_reading' => $data['enabled']]);
        AuditLog::create([
            'user_id' => $request->user()->id, 'action' => 'DOUBLE_READING_CONFIG',
            'description' => "Doble lectura de «{$type->name}»: ".($data['enabled'] ? 'encendida' : 'apagada'),
            'model_type' => StudyType::class, 'model_id' => $type->id,
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', 'Configuración guardada.');
    }
}

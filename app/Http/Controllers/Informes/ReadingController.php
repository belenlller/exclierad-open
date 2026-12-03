<?php

namespace App\Http\Controllers\Informes;

use App\Domain\Informes\DoubleReading;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Study;
use App\Support\Informes\StudyScope;
use Illuminate\Http\Request;

/** Doble lectura de mastografía (cédula 127): estado y registro de lecturas. */
class ReadingController extends Controller
{
    public function show(Request $request, Study $study, int $studyType)
    {
        abort_unless(StudyScope::allows($request->user(), $study), 404);

        return response()->json(DoubleReading::state($study->id, $studyType));
    }

    public function store(Request $request, Study $study, int $studyType)
    {
        abort_unless(StudyScope::allows($request->user(), $study), 404);
        // Cédula 127: la lectura es una firma de convalidación; la firma un médico con perfil de firma.
        abort_unless(\App\Domain\Informes\SigningProfile::isPhysicianSigner($request->user()), 403, 'La lectura la firma un médico con perfil de firma.');
        $data = $request->validate([
            'category' => 'required|string|max:10',
            'note' => 'nullable|string|max:2000',
            'validates_reading_id' => 'nullable|integer',
        ]);
        $belongs = $study->studyTypes()->whereKey($studyType)->exists();
        abort_unless($belongs, 422, 'El servicio no pertenece a este estudio.');

        $reading = DoubleReading::record($request->user(), $study->id, $studyType, $data['category'], $data['note'] ?? null, $data['validates_reading_id'] ?? null);

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'DOUBLE_READING_RECORDED',
            'description' => "Lectura {$reading->round} BI-RADS {$reading->category}".($reading->round === 3 ? " (valida la lectura #{$reading->validates_reading_id})" : ''),
            'patient_id' => $study->patient_id,
            'study_id' => $study->id,
            'model_type' => $reading::class,
            'model_id' => $reading->id,
            'new_values' => ['round' => $reading->round, 'category' => $reading->category],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json(DoubleReading::state($study->id, $studyType));
    }
}

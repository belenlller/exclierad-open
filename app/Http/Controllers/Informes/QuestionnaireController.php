<?php

namespace App\Http\Controllers\Informes;

use App\Domain\Informes\FormSchema;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\FormInvite;
use App\Models\FormResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Cuestionario que contesta el paciente desde su teléfono con el enlace de FormInvite (cédula 103).
 * Sin sesión: el token opaco es la llave, caduca en 72 h y se usa una vez. Sin datos del paciente
 * ni del estudio en la página, como el portal de resultados: solo el título del cuestionario.
 */
class QuestionnaireController extends Controller
{
    public function show(string $token)
    {
        $invite = FormInvite::findUsable($token);
        if (! $invite) {
            return Inertia::render('Informes/Cuestionario', ['expired' => true]);
        }
        $form = $invite->definition;
        $fields = collect($form->fields)->map(fn ($f) => in_array($f['type'], ['select', 'multiselect'], true)
            ? $f + ['resolved_options' => FormSchema::optionsFor($f)] : $f)->all();

        return Inertia::render('Informes/Cuestionario', [
            'expired' => false,
            'token' => $token,
            'title' => $form->name,
            'fields' => $fields,
        ]);
    }

    public function store(Request $request, string $token)
    {
        $invite = FormInvite::findUsable($token);
        abort_unless($invite, 410, 'El enlace ya se usó o caducó.');
        $data = $request->validate(['data' => 'array']);
        $form = $invite->definition;
        // Un solo uso aunque lleguen dos envíos a la vez (revisión de seguridad 2.0, M3): el enlace se toma con
        // una actualización condicionada y solo quien la gana guarda la respuesta.
        $response = \Illuminate\Support\Facades\DB::transaction(function () use ($invite, $form, $data) {
            $claimed = \App\Models\FormInvite::whereKey($invite->id)->whereNull('used_at')->update(['used_at' => now()]);
            abort_unless($claimed === 1, 410, 'El enlace ya se usó o caducó.');

            return FormResponse::create([
                'form_definition_id' => $form->id, 'study_id' => $invite->study_id, 'study_type_id' => $form->study_type_id,
                'fields_snapshot' => $form->fields, 'data' => FormSchema::cleanResponse($form->fields, $data['data'] ?? []),
                'user_id' => null, 'answered_by' => 'paciente',
            ]);
        });
        AuditLog::create([
            'action' => 'FORM_RESPONSE_PATIENT', 'description' => "Cuestionario «{$form->name}» contestado por el paciente",
            'patient_id' => $invite->study?->patient_id, 'study_id' => $invite->study_id,
            'model_type' => FormResponse::class, 'model_id' => $response->id,
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return Inertia::render('Informes/Cuestionario', ['expired' => false, 'done' => true, 'title' => $form->name]);
    }
}

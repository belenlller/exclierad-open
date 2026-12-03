<?php

namespace App\Http\Controllers;

use App\Models\FormDraft;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Autoguardado transversal de formularios (healthcare: nunca perder captura).
 * El front (composable useAutosave) hace upsert silencioso del estado del form;
 * al enviar con éxito, lo descarta. Un borrador por (usuario, form_key).
 */
class FormDraftController extends Controller
{
    /** Tope de un borrador serializado (el doble de lo que deja pasar `keepalive` en el navegador). */
    public const MAX_PAYLOAD_BYTES = 131072;

    /** Recuperar el borrador del usuario para un formulario (o null). */
    public function show(string $formKey)
    {
        $draft = FormDraft::where('user_id', Auth::id())
            ->where('form_key', $formKey)
            ->first();

        return response()->json([
            'payload' => $draft?->payload,
            'updated_at' => $draft?->updated_at?->toIso8601String(),
        ]);
    }

    /** Guardar/actualizar el borrador (upsert idempotente). */
    public function store(Request $request, string $formKey)
    {
        // Sin tope cabían 64 MB por petición (lo que deja nginx) en claves libres: en el demo público cualquier
        // visitante llenaba la base. El navegador manda el borrador con `keepalive`, que no pasa de 64 KiB, así que
        // ningún formulario real llega a este tope. Las claves son las de useAutosave (agenda.cita, expediente.nota.N…).
        abort_unless(preg_match('/^[A-Za-z0-9._-]{1,120}$/', $formKey) === 1, 404);
        $validated = $request->validate([
            'payload' => 'required|array',
        ]);
        abort_if(strlen((string) json_encode($validated['payload'])) > self::MAX_PAYLOAD_BYTES, 413, 'El borrador es demasiado grande.');

        FormDraft::updateOrCreate(
            ['user_id' => Auth::id(), 'form_key' => $formKey],
            ['payload' => $validated['payload']],
        );

        return response()->json(['saved' => true]);
    }

    /** Descartar el borrador (tras envío exitoso o por decisión del usuario). */
    public function destroy(string $formKey)
    {
        FormDraft::where('user_id', Auth::id())
            ->where('form_key', $formKey)
            ->delete();

        return response()->json(['deleted' => true]);
    }
}

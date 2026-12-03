<?php

namespace App\Policies;

use App\Enums\StudyStatus;
use App\Models\Interpretation;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Autorización a nivel de objeto para interpretaciones (M-001 / H-004).
 *
 * Regla central: los BORRADORES no son un resultado oficial — solo los ve
 * quien tiene permiso de edición (gate 'escribir-interpretacion': médicos).
 * Lo aprobado lo ven los perfiles del gate 'consultar-interpretaciones' (incluye
 * a Recepción, que lo imprime y entrega en mostrador).
 */
class InterpretationPolicy
{
    public function view(User $user, Interpretation $interpretation): bool
    {
        $isApproved = (int) $interpretation->status === StudyStatus::APROBADO->value;

        if (! $isApproved) {
            // Borrador: solo perfiles con permiso de edición (H-004).
            return $user->can('escribir-interpretacion');
        }

        return $user->can('consultar-interpretaciones');
    }

    public function create(User $user): bool
    {
        return $user->can('escribir-interpretacion');
    }

    /**
     * Aprueba (y firma) el radiólogo asignado al estudio; si el estudio no tiene radiólogo asignado,
     * el autor del reporte. Un supervisor (admin, radiólogo maestro) aprueba cualquiera.
     */
    public function approve(User $user, Interpretation $interpretation): Response
    {
        if (! $user->can('aprobar-interpretacion')) {
            return Response::deny('Tu perfil no aprueba interpretaciones.');
        }
        // Cédula 119: lo que transcribió quien no tiene perfil de firma (residente) lo valida y firma el
        // maestro (o el admin supervisor), como en la calificación docente; no el radiólogo asignado.
        if ($interpretation->practice_source_id && ! \App\Domain\Informes\SigningProfile::canValidateTranscription($user)) {
            return Response::deny('Lo transcribió un residente: lo valida y firma un radiólogo maestro.');
        }
        if ($user->can('supervisar-interpretaciones')) {
            return Response::allow();
        }

        $responsible = $interpretation->study?->radiologist_id ?? $interpretation->user_id;

        return (int) $responsible === (int) $user->id
            ? Response::allow()
            : Response::deny('Solo el radiólogo asignado al estudio o un supervisor puede aprobar este reporte.');
    }
}

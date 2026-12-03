<?php

namespace App\Policies;

use App\Models\ConsentForm;
use App\Models\Study;
use App\Models\User;
use App\Support\StudyAccess;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Consentimientos desde la pestaña genérica «Consentimientos» (POST /studies/{id}/consents y
 * POST /consents/{id}/sign).
 *
 * Antes las dos rutas solo pedían `ver-interpretaciones`: cualquier perfil con ese permiso (incluida
 * la capturista) podía crear o marcar firmado el consentimiento de CUALQUIER estudio cambiando el id,
 * también el de la ilustración para paciente, que es el candado de ese módulo. Ahora:
 *  - El estudio tiene que estar al alcance del usuario (StudyAccess: unidad y radiólogo asignado).
 *  - Firmar es editar: ni la capturista (solo agrega) ni dependencia (solo consulta).
 *  - Cada tipo puede pedir además el Gate de su módulo (ConsentForm::TYPE_GATES).
 *  - Los tipos que nacen en su módulo (ConsentForm::MODULE_TYPES) solo se firman en su módulo.
 */
class ConsentFormPolicy
{
    /** Crear un consentimiento genérico de `$type` en el estudio. Uso: [ConsentForm::class, $study, $type]. */
    public function create(User $user, Study $study, string $type): Response
    {
        if (ConsentForm::isModuleOnly($type)) {
            return Response::deny('Este consentimiento se genera desde su propio módulo.');
        }
        if (! StudyAccess::canAttend($user, $study)) {
            return Response::deny('Este estudio no está a su cargo.');
        }
        $gate = ConsentForm::TYPE_GATES[$type] ?? null;
        if ($gate && ! Gate::forUser($user)->allows($gate)) {
            return Response::deny('Su perfil no puede generar este tipo de consentimiento.');
        }

        return Response::allow();
    }

    public function sign(User $user, ConsentForm $consent): Response
    {
        if (ConsentForm::isModuleOnly($consent->type)) {
            return Response::deny('Este consentimiento se firma desde su propia pestaña.');
        }

        $study = $consent->study;
        if (! $study || ! StudyAccess::canAttend($user, $study)) {
            return Response::deny('Este consentimiento es de un estudio que no está a su cargo.');
        }
        if (! Gate::forUser($user)->allows('editar')) {
            return Response::deny('Su perfil no puede marcar consentimientos como firmados.');
        }
        $gate = ConsentForm::TYPE_GATES[$consent->type] ?? null;
        if ($gate && ! Gate::forUser($user)->allows($gate)) {
            return Response::deny('Su perfil no puede firmar este tipo de consentimiento.');
        }

        return Response::allow();
    }
}

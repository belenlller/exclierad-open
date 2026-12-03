<?php

namespace App\Policies;

use App\Models\Study;
use App\Models\StudyIllustration;
use App\Models\User;
use App\Support\StudyAccess;
use Illuminate\Support\Facades\Gate;

/**
 * Alcance de la ilustración para paciente.
 *
 * El Gate `ilustrar-mastografia` dice QUIÉN puede ilustrar (médico que interpreta y admin); esta
 * policy dice SOBRE QUÉ ESTUDIO, con la misma regla que la bandeja de Procedimientos
 * (App\Support\StudyAccess): admin todo; el resto, su unidad y, si no tiene «Ver todos los
 * procedimientos», solo donde es el radiólogo asignado.
 */
class StudyIllustrationPolicy
{
    /** ¿Puede ilustrar (y preparar el consentimiento de) este estudio? Uso: [StudyIllustration::class, $study]. */
    public function illustrate(User $user, Study $study): bool
    {
        return Gate::forUser($user)->allows('ilustrar-mastografia') && StudyAccess::canAttend($user, $study);
    }

    public function view(User $user, StudyIllustration $illustration): bool
    {
        $study = $illustration->study;

        return $study !== null && $this->illustrate($user, $study);
    }

    public function approve(User $user, StudyIllustration $illustration): bool
    {
        return $this->view($user, $illustration);
    }

    public function discard(User $user, StudyIllustration $illustration): bool
    {
        return $this->view($user, $illustration);
    }
}

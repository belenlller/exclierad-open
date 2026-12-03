<?php

declare(strict_types=1);

namespace App\Domain\Colaboracion;

use App\Models\CollabSession;
use App\Models\Study;
use App\Models\User;
use App\Support\ImagingScope;
use App\Support\ReferrerImaging;
use Illuminate\Support\Facades\Gate;

/**
 * Quién puede estar en una sesión de colaboración. Mismo criterio que el visor y el proxy DICOMweb
 * (ViewerStudy::allows y DicomWebController::guardLocal): personal activo con `ver-imagenes` y dentro de su sede
 * (ImagingScope). El médico referente queda fuera: su alcance es otro (ReferrerImaging) y no abre ZIP locales.
 * Además de poder ver el estudio, hay que ser el anfitrión o un invitado, y la sesión debe seguir activa.
 */
final class CollabAccess
{
    public static function canViewStudy(User $user, Study $study, string $uid, bool $local): bool
    {
        if (! ($user->active ?? true) || ReferrerImaging::isReferrer($user)) {
            return false;
        }
        if (! Gate::forUser($user)->allows('ver-imagenes') || ! ImagingScope::allowsStudy($user, $study)) {
            return false;
        }

        return $local || ImagingScope::allowsUid($user, $uid);
    }

    /** Puede entrar: participante (o anfitrión), sesión activa y permiso vigente sobre el estudio. */
    public static function canJoin(User $user, CollabSession $session): bool
    {
        if (! $session->isActive()) {
            return false;
        }
        if (! $session->isHost($user) && $session->participantFor($user) === null) {
            return false;
        }
        $study = $session->study;

        return $study !== null && self::canViewStudy($user, $study, $session->study_instance_uid, $session->study_image_id !== null);
    }
}

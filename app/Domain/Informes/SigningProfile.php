<?php

namespace App\Domain\Informes;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Interpretation;
use App\Models\InterpretationSignature;
use App\Models\User;

/**
 * Quién firma qué (cédula 119, 126 y 127), con los roles y permisos que ya existen; no hay roles nuevos.
 * decisión de producto (2026-11-19): el modelo maestro y residente de Hospital Escuela da los niveles.
 *
 *  - Nivel 1, transcripción: quien redacta sin perfil de firma (el residente) firma su transcripción y la
 *    deja por validar. Solo el autor de la práctica, y solo un usuario sin perfil de firma.
 *  - Nivel 2, validación y firma: un médico con perfil de firma (gate `aprobar-interpretacion` y rol
 *    médico) aprueba. Lo que transcribió un residente lo valida y firma un supervisor (maestro o admin,
 *    gate `supervisar-interpretaciones`), como en la calificación docente.
 *  - Doble lectura: las dos lecturas las firman médicos distintos con perfil de firma; el tercer médico
 *    que dirime es un radiólogo maestro; firma el informe uno de los lectores que cuentan para la
 *    categoría final o el maestro.
 */
class SigningProfile
{
    /** Roles médicos que firman (el admin aprueba por la policy, pero no es médico lector). */
    public const PHYSICIAN_ROLES = [UserRole::MEDICO, UserRole::DOCTOR_EXTERNO, UserRole::RADIOLOGO_MAESTRO];

    /** ¿Tiene perfil de firma de médico? */
    public static function isPhysicianSigner(User $user): bool
    {
        return in_array($user->role, self::PHYSICIAN_ROLES, true) && $user->can('aprobar-interpretacion');
    }

    /** ¿Firma el nivel 1 (transcripción)? El autor de la práctica, sin perfil de firma. */
    public static function canSignTranscription(User $user, Interpretation $practice): bool
    {
        return $practice->kind === 'practica'
            && (int) $practice->user_id === (int) $user->id
            && ! $user->can('aprobar-interpretacion');
    }

    /** ¿Valida lo que transcribió alguien sin perfil de firma? El supervisor (maestro). */
    public static function canValidateTranscription(User $user): bool
    {
        return $user->can('aprobar-interpretacion') && $user->can('supervisar-interpretaciones');
    }

    /** ¿Puede ser el tercer médico que dirime una doble lectura? El radiólogo maestro. */
    public static function canArbitrate(User $user): bool
    {
        return $user->role === UserRole::RADIOLOGO_MAESTRO && $user->can('supervisar-interpretaciones');
    }

    /**
     * ¿Puede firmar un informe con doble lectura ya convalidada? Un lector cuya lectura cuenta para la
     * categoría final o un maestro.
     */
    public static function canSignDoubleRead(User $user, array $state): bool
    {
        if (self::canArbitrate($user)) {
            return true;
        }
        $counting = collect($state['readings'] ?? [])
            ->filter(fn ($r) => $r['round'] < 3 && $r['category'] === $state['final_category'])
            ->pluck('user.id')->map(fn ($id) => (int) $id);

        return self::isPhysicianSigner($user) && $counting->contains((int) $user->id);
    }
    // ── Matriz 2, renglón 60: triple firma configurable por servicio ────────────────────────────────
    //
    // Cada servicio (study_types.report_signature_levels) pide 1, 2 o 3 firmas. Sin roles nuevos:
    //  - 1 (o nulo): firma quien aprueba, como siempre.
    //  - 2: elaboración (el autor de la versión, o la transcripción firmada del residente) y aprobación
    //    por un médico distinto del autor.
    //  - 3: elaboración, revisión por un médico con perfil de firma distinto del autor, y aprobación por
    //    un radiólogo maestro distinto de los dos anteriores.
    // Las firmas van atadas a una versión (un renglón de interpretations) y a la huella del contenido:
    // corregir el informe crea otra versión y vuelve a pedirlas.

    public const LEVEL_ELABORATION = 'elaboracion';

    public const LEVEL_REVIEW = 'revision';

    public const LEVEL_LABELS = [1 => 'Una firma (aprueba el médico)', 2 => 'Dos firmas (elabora y aprueba)', 3 => 'Tres firmas (elabora, revisa y aprueba)'];

    /** Firmas que pide el informe de este servicio (1, 2 o 3). */
    public static function requiredLevels(Interpretation $interpretation): int
    {
        $levels = (int) ($interpretation->studyType?->report_signature_levels ?? 1);

        return max(1, min(3, $levels));
    }

    /** Huella del contenido firmado: técnica, hallazgos, impresión y diagnósticos. */
    public static function contentHash(Interpretation $interpretation): string
    {
        return hash('sha256', implode("\u{1F}", [(string) $interpretation->tecnica, (string) $interpretation->text,
            (string) $interpretation->impresion, json_encode($interpretation->diagnoses)]));
    }

    /** Firmas vigentes de esta versión (las que coinciden con su contenido), por nivel. */
    public static function signaturesOf(Interpretation $interpretation): array
    {
        $hash = self::contentHash($interpretation);

        return InterpretationSignature::with('user:id,name')->where('interpretation_id', $interpretation->id)->get()
            ->filter(fn (InterpretationSignature $s) => hash_equals($s->content_sha256, $hash))
            ->keyBy('level')->all();
    }

    /** ¿Quién elaboró esta versión, con firma? El que firmó elaboración o el residente que firmó su transcripción. */
    public static function elaborationSignerId(Interpretation $interpretation, array $signatures): ?int
    {
        if (isset($signatures[self::LEVEL_ELABORATION])) {
            return (int) $signatures[self::LEVEL_ELABORATION]->user_id;
        }
        $practice = $interpretation->practiceSource;

        return $practice?->transcription_signed_at ? (int) $practice->user_id : null;
    }

    /** Motivo por el que $user no puede firmar $level en esta versión, o null si puede. */
    public static function signBlocker(User $user, Interpretation $interpretation, string $level): ?string
    {
        if ($interpretation->kind !== 'oficial' || ! $interpretation->is_current || (int) $interpretation->status === StudyStatus::APROBADO->value) {
            return 'Solo se firma la versión vigente del informe oficial, antes de aprobarla.';
        }
        $required = self::requiredLevels($interpretation);
        $signatures = self::signaturesOf($interpretation);

        if ($level === self::LEVEL_ELABORATION) {
            if ($required < 2) {
                return 'Este servicio no pide firma de elaboración.';
            }
            if (self::elaborationSignerId($interpretation, $signatures) !== null) {
                return 'La elaboración de esta versión ya está firmada.';
            }

            return (int) $interpretation->user_id === (int) $user->id && $user->can('escribir-interpretacion')
                ? null : 'La elaboración la firma quien escribió esta versión del informe.';
        }

        if ($level === self::LEVEL_REVIEW) {
            if ($required < 3) {
                return 'Este servicio no pide firma de revisión.';
            }
            if (isset($signatures[self::LEVEL_REVIEW])) {
                return 'La revisión de esta versión ya está firmada.';
            }
            $author = self::elaborationSignerId($interpretation, $signatures);
            if ($author === null) {
                return 'Primero se firma la elaboración.';
            }
            if (! self::isPhysicianSigner($user)) {
                return 'La revisión la firma un médico con perfil de firma.';
            }

            return (int) $user->id === $author ? 'Quien elaboró el informe no firma su revisión.' : null;
        }

        return 'Nivel de firma no válido.';
    }

    /** Motivo por el que $user no puede aprobar (última firma) esta versión, o null si puede. */
    public static function approvalBlocker(User $user, Interpretation $interpretation): ?string
    {
        $required = self::requiredLevels($interpretation);
        if ($required < 2) {
            return null;
        }
        $signatures = self::signaturesOf($interpretation);
        $author = self::elaborationSignerId($interpretation, $signatures);
        if ($author === null) {
            return 'Este servicio pide '.$required.' firmas: falta la firma de elaboración.';
        }
        $previous = [$author];
        if ($required === 3) {
            if (! isset($signatures[self::LEVEL_REVIEW])) {
                return 'Este servicio pide tres firmas: falta la firma de revisión.';
            }
            $previous[] = (int) $signatures[self::LEVEL_REVIEW]->user_id;
            if (! self::canArbitrate($user)) {
                return 'Con tres firmas, la aprobación la firma un radiólogo maestro.';
            }
        }

        return in_array((int) $user->id, $previous, true)
            ? 'Quien elaboró o revisó el informe no firma su aprobación.' : null;
    }

    /** Estado de las firmas para la pantalla y el impreso. */
    public static function state(Interpretation $interpretation): array
    {
        $signatures = self::signaturesOf($interpretation);
        $out = fn (?InterpretationSignature $s) => $s ? ['user' => $s->user?->name, 'user_id' => $s->user_id, 'at' => $s->signed_at?->toIso8601String()] : null;
        $practice = $interpretation->practiceSource;
        $elaboration = $out($signatures[self::LEVEL_ELABORATION] ?? null)
            ?? ($practice?->transcription_signed_at ? ['user' => $practice->user?->name, 'user_id' => $practice->user_id,
                'at' => $practice->transcription_signed_at->toIso8601String()] : null);

        return [
            'required' => self::requiredLevels($interpretation),
            'elaboracion' => $elaboration,
            'revision' => $out($signatures[self::LEVEL_REVIEW] ?? null),
        ];
    }
}

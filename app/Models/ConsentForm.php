<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Consentimiento informado (NOM-004 §10). signed_at null = pendiente de firma. */
class ConsentForm extends Model
{
    public const TYPES = [
        'procedimiento' => 'Procedimiento quirúrgico',
        'anestesia' => 'Anestesia',
        'fotografia_clinica' => 'Fotografía clínica',
        'transfusion' => 'Transfusión',
        'datos_personales' => 'Datos personales (LFPDPPP)',
        // Biopsias: procedimiento intervencionista guiado por imagen (BiopsyProcedure::CONSENT_TYPE).
        'biopsia' => 'Biopsia guiada por imagen',
        // Transferencia a la Bóveda del Paciente en Exclie (D-18); texto en PrivacyNotice::exclieConsentText().
        'enlace_exclie' => 'Bóveda del Paciente en Exclie (transferencia)',
        // Por protocolo de estudio (cédula 98 y 108): StudyProtocol::consent_type.
        'contraste' => 'Aplicación de medio de contraste',
        'resonancia' => 'Seguridad en resonancia magnética',
        'estudio_imagen' => 'Estudio de imagen',
    ];

    /**
     * Tipos que solo nacen desde su propio módulo, con texto de plantilla: tienen etiqueta para la
     * pestaña Consentimientos, pero NO están en TYPES, así que el formulario genérico (texto libre) no
     * puede crearlos.
     */
    public const MODULE_TYPES = [
        // Ilustración para paciente en mastografía (App\Domain\Illustration\Services\IllustrationService).
        'ilustracion_mastografia' => 'Ilustración para paciente (mastografía)',
    ];

    /**
     * Gate adicional que pide un tipo para generarlo o firmarlo desde la pestaña genérica (además de
     * tener el estudio a su cargo y, para firmar, poder editar). Ver ConsentFormPolicy.
     */
    public const TYPE_GATES = [
        // El de biopsia es del módulo de Biopsias: quien no participa del caso no lo genera ni lo firma.
        'biopsia' => 'registrar-envio-patologia',
    ];

    /** Etiquetas de todos los tipos (para mostrar). */
    public static function labels(): array
    {
        return self::TYPES + self::MODULE_TYPES;
    }

    /** ¿Este tipo solo se genera y se firma desde su propio módulo? */
    public static function isModuleOnly(?string $type): bool
    {
        return $type !== null && array_key_exists($type, self::MODULE_TYPES);
    }

    protected $fillable = [
        'patient_id', 'study_id', 'created_by', 'type', 'content',
        'signature_path', 'witness', 'signed_at',
    ];

    protected function casts(): array
    {
        return ['signed_at' => 'datetime'];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }
}

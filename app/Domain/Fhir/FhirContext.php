<?php

namespace App\Domain\Fhir;

use App\Models\FhirAccessToken;
use App\Models\FhirClient;
use Illuminate\Http\Request;

/**
 * Quién pregunta y con qué derecho: el cliente autenticado (Bearer) y lo que declara en la petición —
 * el id de consentimiento (`X-Exclie-Consent`) o la puerta de emergencia (`X-Exclie-Break-Glass: motivo`)
 * con su actor opcional (`X-Exclie-Actor`, p. ej. la cédula o el id del médico que la abre).
 */
final class FhirContext
{
    public const ATTRIBUTE = 'fhir_context';

    public function __construct(
        public readonly FhirClient $client,
        public readonly FhirAccessToken $token,
        public readonly ?string $consentRef,
        public readonly ?string $breakGlassReason,
        public readonly ?string $actor,
    ) {}

    public static function fromRequest(Request $request, FhirClient $client, FhirAccessToken $token): self
    {
        $consent = trim((string) $request->header('X-Exclie-Consent', ''));
        $consent = preg_match('/^[A-Za-z0-9._:\-]{1,128}$/', $consent) ? $consent : null;

        $reason = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $request->header('X-Exclie-Break-Glass', '')));
        $reason = $reason !== '' ? mb_substr($reason, 0, 255) : null;

        $actor = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $request->header('X-Exclie-Actor', '')));
        $actor = $actor !== '' ? mb_substr($actor, 0, 255) : null;

        return new self($client, $token, $consent, $reason, $actor);
    }

    public static function of(Request $request): self
    {
        $ctx = $request->attributes->get(self::ATTRIBUTE);
        if (! $ctx instanceof self) {
            throw FhirException::unauthorized();
        }

        return $ctx;
    }

    /**
     * Huella del host para los enlaces firmados: la firma es relativa (no ve el host) y varios centros pueden
     * compartir código y APP_KEY; sin esto, un enlace de un centro abriría el estudio con el mismo id en otro.
     */
    public static function hostTag(Request $request): string
    {
        return substr(hash_hmac('sha256', 'fhir-host|'.strtolower($request->getHost()), (string) config('app.key')), 0, 16);
    }

    /** Identificador del nodo: https://<host> (meta.source). Detrás del frontal el TLS lo termina el borde. */
    public static function baseUrl(Request $request): string
    {
        return 'https://'.$request->getHost();
    }
}

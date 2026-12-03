<?php

namespace App\Domain\Fhir;

use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Error del nodo FHIR que sale como OperationOutcome. Los mensajes NUNCA llevan datos del paciente:
 * «no existe», «sin consentimiento» y «CURP no verificada» son el mismo 404.
 */
class FhirException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $issueCode,
        string $diagnostics,
        public readonly array $headers = [],
    ) {
        parent::__construct($diagnostics);
    }

    /** El 404 uniforme del contrato. */
    public static function notFound(): self
    {
        return new self(404, 'not-found', 'Recurso no encontrado.');
    }

    public static function forbidden(string $why = 'Operación no permitida para este acceso.'): self
    {
        return new self(403, 'forbidden', $why);
    }

    public static function invalid(string $why): self
    {
        return new self(400, 'invalid', $why);
    }

    public static function notSupported(string $why): self
    {
        return new self(400, 'not-supported', $why);
    }

    public static function unauthorized(): self
    {
        return new self(401, 'login', 'Token de acceso ausente, vencido o inválido.', ['WWW-Authenticate' => 'Bearer realm="fhir"']);
    }

    public static function tooMany(int $retryAfter): self
    {
        return new self(429, 'throttled', 'Límite de peticiones por minuto excedido.', ['Retry-After' => (string) max(1, $retryAfter)]);
    }

    public function render(): Response
    {
        return FhirResponse::outcome($this->status, $this->issueCode, $this->getMessage(), $this->headers);
    }
}

<?php

namespace App\Support;

use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Lo que va al registro de errores cuando falla un servicio externo (facturación, IA, correo): código de estado,
 * tipo de error y longitud, nunca el cuerpo ni el mensaje del tercero. Los proveedores repiten lo que se les mandó
 * (RFC y nombre del receptor, texto clínico, el correo del destinatario) y el registro no es lugar para eso
 * (revisión de seguridad del 23-nov, hallazgo 4).
 */
final class ThirdPartyLog
{
    /** Rutas donde los proveedores conocidos dejan el tipo de error (Anthropic, Google y genéricas). */
    private const TYPE_PATHS = ['error.type', 'error.status', 'error.code', 'type', 'code', 'error'];

    /**
     * Resumen de una respuesta HTTP fallida.
     *
     * @return array{status: int, error_type: ?string, length: int}
     */
    public static function response(Response $response): array
    {
        return ['status' => $response->status()] + self::payload($response->body());
    }

    /**
     * Resumen de un cuerpo ya leído (JSON o texto).
     *
     * @return array{error_type: ?string, length: int}
     */
    public static function payload(string $raw): array
    {
        $json = json_decode($raw, true);

        return ['error_type' => is_array($json) ? self::errorType($json) : null, 'length' => strlen($raw)];
    }

    /**
     * Resumen de una excepción que trae texto del tercero (respuesta del servidor de correo, mensaje del
     * proveedor de facturación): su clase, su código y la longitud del mensaje.
     *
     * @return array{error_type: string, code: int|string, length: int}
     */
    public static function exception(Throwable $e): array
    {
        return ['error_type' => class_basename($e), 'code' => $e->getCode(), 'length' => strlen($e->getMessage())];
    }

    /**
     * Tipo de error del JSON del proveedor, solo si tiene forma de código (letras, números, punto, guion y guion
     * bajo, sin espacios): un texto libre nunca pasa por aquí.
     */
    public static function errorType(array $json): ?string
    {
        foreach (self::TYPE_PATHS as $path) {
            $value = data_get($json, $path);
            if ((is_string($value) || is_int($value)) && preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', (string) $value)) {
                return (string) $value;
            }
        }

        return null;
    }
}

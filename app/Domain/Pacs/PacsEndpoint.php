<?php

namespace App\Domain\Pacs;

use Illuminate\Support\Facades\Log;

/**
 * Regla de transporte hacia Orthanc: SOLO por la misma máquina (http://127.0.0.1, localhost o ::1) o por
 * TLS (https://). Orthanc nunca se alcanza por HTTP plano a una IP o nombre público: las credenciales de
 * Basic Auth y el DICOM viajarían en claro. Con una PACS_ORTHANC_URL que no cumple, el PACS queda APAGADO
 * (proxy DICOMweb, ligado, miniaturas) y se deja un aviso en el log.
 */
final class PacsEndpoint
{
    private const LOOPBACK = ['127.0.0.1', 'localhost', '::1', '[::1]'];

    /** ¿Hay credenciales y la URL cumple la regla de transporte? */
    public static function configured(): bool
    {
        if (empty(config('services.pacs.password'))) {
            return false;
        }

        $url = (string) config('services.pacs.base_url');
        if (self::allows($url)) {
            return true;
        }

        self::warnOnce($url);

        return false;
    }

    /** https:// a cualquier host, o http:// solo a loopback. Cualquier otra cosa (o una URL rota) no. */
    public static function allows(string $url): bool
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);

        return $scheme === 'https'
            || ($scheme === 'http' && (in_array($host, self::LOOPBACK, true) || preg_match('/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $host) === 1));
    }

    private static function warnOnce(string $url): void
    {
        static $warned = [];
        $host = (string) (parse_url($url, PHP_URL_HOST) ?: 'url inválida');
        if (isset($warned[$host])) {
            return;
        }
        $warned[$host] = true;

        Log::warning('PACS apagado: PACS_ORTHANC_URL debe ser http://127.0.0.1 (misma máquina) o https:// (TLS). Orthanc nunca va por HTTP plano a otra máquina.', [
            'host' => $host,
            'scheme' => parse_url($url, PHP_URL_SCHEME),
        ]);
    }
}

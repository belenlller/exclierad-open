<?php

namespace App\Domain\Pacs;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Proxy DICOMweb hacia Orthanc, del lado del servidor (Basic Auth inyectada aquí, nunca en el navegador).
 * Lo usan el visor del personal y del portal (Api\DicomWebController, /api/dicomweb) y el nodo FHIR
 * (/fhir/r4/dicomweb). La AUTORIZACIÓN la hace cada llamador ANTES de llegar aquí.
 */
class DicomWebProxy
{
    /**
     * QIDO-RS / metadata (application/dicom+json). Devuelve el cuerpo crudo con las direcciones de Orthanc
     * reescritas a `$publicPrefix`, o null si no hay PACS, falló o el cuerpo no es JSON (el llamador
     * responde lista vacía). El cuerpo no se decodifica (C-4: una angiotomografía de >4,000 cortes pasaba
     * del memory_limit).
     */
    public function json(Request $request, string $subPath, string $publicPrefix): ?string
    {
        if (! PacsEndpoint::configured()) {
            return null;
        }

        $cfg = config('services.pacs');
        $url = rtrim($cfg['base_url'], '/').'/dicom-web/'.$subPath;

        try {
            $resp = Http::withBasicAuth((string) $cfg['user'], (string) $cfg['password'])
                ->withHeaders(['Accept' => 'application/dicom+json'])
                ->timeout(30)
                ->get($url, $request->query());
        } catch (\Throwable $e) {
            Log::warning('PACS QIDO proxy failed', ['path' => $subPath, 'error' => $e->getMessage()]);

            return null;
        }

        if (! $resp->successful()) {
            return null;
        }

        $body = $resp->body();
        // Basta el primer carácter visible (sin ltrim, que copiaría el cuerpo entero).
        if (! in_array($body[strspn($body, " \t\r\n")] ?? '', ['[', '{'], true)) {
            return null;
        }

        return $this->rewriteOrthancUrls($body, $publicPrefix);
    }

    /** WADO-RS (binario / multipart), preservando el Content-Type de Orthanc. */
    public function binary(Request $request, string $subPath, string $defaultAccept): StreamedResponse
    {
        if (! PacsEndpoint::configured()) {
            abort(404, 'PACS no configurado.');
        }

        $cfg = config('services.pacs');
        $url = rtrim($cfg['base_url'], '/').'/dicom-web/'.$subPath;
        $accept = $this->framesAccept($subPath, (string) $request->header('Accept', $defaultAccept));

        $resp = Http::withBasicAuth((string) $cfg['user'], (string) $cfg['password'])
            ->withHeaders(['Accept' => $accept])
            ->timeout(120)
            ->get($url, $request->query());

        if (! $resp->successful()) {
            Log::error('PACS WADO-RS proxy failed', ['path' => $subPath, 'status' => $resp->status()]);
            abort(502, 'Error obteniendo DICOM del PACS.');
        }

        $body = $resp->body();
        $contentType = $resp->header('Content-Type') ?: $accept;

        return response()->stream(function () use ($body) {
            echo $body;
            flush();
        }, 200, [
            'Content-Type' => $contentType,
            'Content-Length' => (string) strlen($body),
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /** Sintaxis que se pueden pedir para los cuadros por configuración (config/viewer.php, cédula 62). */
    public const FRAME_TRANSFER_SYNTAXES = [
        '1.2.840.10008.1.2.4.80', '1.2.840.10008.1.2.4.70', '1.2.840.10008.1.2.4.81',
        '1.2.840.10008.1.2.4.51', '1.2.840.10008.1.2.4.50', '1.2.840.10008.1.2.5',
    ];

    /** Sintaxis con pérdida (JPEG-LS casi sin pérdida, JPEG base y extendido, JPEG 2000 y HTJ2K con pérdida). */
    public const LOSSY_TRANSFER_SYNTAXES = [
        '1.2.840.10008.1.2.4.81', '1.2.840.10008.1.2.4.51', '1.2.840.10008.1.2.4.50', '1.2.840.10008.1.2.4.91',
        '1.2.840.10008.1.2.4.203', '1.2.840.10008.1.2.4.100', '1.2.840.10008.1.2.4.102',
    ];

    /**
     * Poco ancho de banda (cédula 62): si hay una sintaxis configurada y el visor pide un cuadro sin exigir
     * una en particular (`transfer-syntax=*` o sin parámetro), se pide a Orthanc ya comprimido. Si el cliente
     * pide una sintaxis concreta, se respeta. Un valor fuera de la lista se ignora.
     */
    public function framesAccept(string $subPath, string $accept): string
    {
        // Segunda matriz, renglón 28: con «sin compresión con pérdida» encendido por el administrador, ningún
        // cuadro sale con una sintaxis con pérdida, ni la configurada ni la que pida el cliente. El ajuste solo se
        // lee cuando hay una sintaxis con pérdida de por medio.
        if (str_contains($subPath, '/frames/')) {
            $clientLossy = preg_match('/transfer-syntax\s*=\s*"?([0-9.]+)/i', $accept, $m) === 1 && in_array($m[1], self::LOSSY_TRANSFER_SYNTAXES, true);
            $configLossy = in_array((string) config('viewer.frames_transfer_syntax', ''), self::LOSSY_TRANSFER_SYNTAXES, true);
            if (($clientLossy || $configLossy) && \App\Http\Controllers\Api\ViewerPreferencesController::losslessOnly()) {
                return $clientLossy ? 'multipart/related; type="application/octet-stream"; transfer-syntax=*' : $accept;
            }
        }
        $syntax = (string) config('viewer.frames_transfer_syntax', '');
        if ($syntax === '' || ! in_array($syntax, self::FRAME_TRANSFER_SYNTAXES, true) || ! str_contains($subPath, '/frames/')) {
            return $accept;
        }
        if (preg_match('/transfer-syntax\s*=\s*"?([0-9.]+)/i', $accept)) {
            return $accept;
        }

        return 'multipart/related; type="application/octet-stream"; transfer-syntax='.$syntax;
    }

    /**
     * Orthanc arma los `BulkDataURI` (y el `RetrieveURL` de QIDO) con su propia dirección
     * (http://127.0.0.1:8042/dicom-web/…), que el navegador no alcanza y que además saltaría el control de
     * acceso. Se reescriben al proxy público (`$publicPrefix`, terminado en «/»), donde vuelven a pasar
     * por la autorización. Reemplazo de texto sobre el JSON crudo, con diagonales escapadas o sin escapar.
     */
    public function rewriteOrthancUrls(string $body, string $publicPrefix): string
    {
        $orthanc = rtrim((string) config('services.pacs.base_url'), '/').'/dicom-web/';

        $body = str_replace(
            [$orthanc, str_replace('/', '\\/', $orthanc)],
            [$publicPrefix, str_replace('/', '\\/', $publicPrefix)],
            $body,
        );

        // Respaldo: si Orthanc se anuncia con otra dirección (DicomWeb.Host, otro nombre del equipo), sus
        // BulkDataURI no coinciden con base_url y se reescriben uno por uno.
        if (str_contains($body, '/dicom-web/studies/') || str_contains($body, '\\/dicom-web\\/studies\\/')) {
            $body = preg_replace_callback('#"BulkDataURI"\s*:\s*"([^"]*)"#', function (array $m) use ($publicPrefix) {
                $uri = str_replace('\\/', '/', $m[1]);

                return preg_match('#^(?:https?://[^/]+)?/(?:[^?]*/)?dicom-web/(studies/.+)$#', $uri, $u)
                    ? '"BulkDataURI":"'.$publicPrefix.$u[1].'"'
                    : $m[0];
            }, $body);
        }

        return $body;
    }
}

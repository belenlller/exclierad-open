<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Exceptions\BillingException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente HTTP de Facturapi (CFDI 4.0). Solo habla con Facturapi; no conoce de estudios ni pagos.
 *
 * Autenticación: HTTP Basic con la llave como usuario y contraseña vacía.
 * - Operaciones de organización (clientes, facturas, cancelar): **Secret Key de la organización**
 *   (`services.facturapi.api_key`, o la del emisor que se pase en `$secretKey`).
 * - Operaciones de cuenta (administrar organizaciones, subir CSD): **User Key** (`services.facturapi.user_key`).
 */
class FacturapiClient
{
    private function base(): string
    {
        return rtrim((string) config('services.facturapi.base_url'), '/');
    }

    /** Cliente HTTP autenticado con la llave dada (o la de la organización por defecto). */
    private function http(?string $secretKey = null): PendingRequest
    {
        $key = $secretKey ?: (string) config('services.facturapi.api_key');
        if ($key === '') {
            throw new BillingException('FACTURAPI_KEY no configurada.', 500);
        }

        return Http::timeout((int) config('services.facturapi.timeout', 60))
            ->withBasicAuth($key, '')
            ->acceptJson();
    }

    /** Cliente HTTP con la User Key (operaciones de cuenta: organizaciones / CSD). */
    private function accountHttp(): PendingRequest
    {
        $key = (string) config('services.facturapi.user_key');
        if ($key === '') {
            throw new BillingException('FACTURAPI_USER_KEY no configurada (requerida para administrar organizaciones/CSD).', 500);
        }

        return Http::timeout((int) config('services.facturapi.timeout', 60))
            ->withBasicAuth($key, '')
            ->acceptJson();
    }

    /** Normaliza errores de Facturapi a BillingException. */
    private function fail(string $context, \Illuminate\Http\Client\Response $response): never
    {
        $body = $response->json();
        // Sin el cuerpo: el error de Facturapi puede traer el RFC y el nombre del receptor (revisión del 23-nov).
        Log::warning("FacturapiClient: {$context}", \App\Support\ThirdPartyLog::response($response));
        $message = is_array($body) ? ($body['message'] ?? $response->body()) : $response->body();
        throw new BillingException("Facturapi: {$message}", 502, is_array($body) ? $body : null);
    }

    // ---- Clientes (receptores) ------------------------------------------------------------------

    public function createCustomer(array $data, ?string $secretKey = null): array
    {
        $r = $this->http($secretKey)->post($this->base().'/customers', $data);

        return $r->successful() ? $r->json() : $this->fail('createCustomer falló', $r);
    }

    public function updateCustomer(string $id, array $data, ?string $secretKey = null): array
    {
        $r = $this->http($secretKey)->put($this->base()."/customers/{$id}", $data);

        return $r->successful() ? $r->json() : $this->fail('updateCustomer falló', $r);
    }

    /** Valida los datos fiscales de un receptor contra el SAT (LCO). */
    public function validateCustomer(string $id, ?string $secretKey = null): array
    {
        $r = $this->http($secretKey)->get($this->base()."/customers/{$id}/tax-info-validation");

        return $r->successful() ? $r->json() : $this->fail('validateCustomer falló', $r);
    }

    // ---- Facturas (CFDI) ------------------------------------------------------------------------

    /**
     * Crea y TIMBRA un CFDI (en test devuelve un CFDI de prueba, livemode=false).
     * $data debe traer: customer, use, payment_form, payment_method ('PUE'), items[].
     */
    public function createInvoice(array $data, ?string $secretKey = null): array
    {
        $r = $this->http($secretKey)->post($this->base().'/invoices', $data);

        return $r->successful() ? $r->json() : $this->fail('createInvoice (timbrado) falló', $r);
    }

    /**
     * Cancela un CFDI. $motive = clave SAT (01 comprobante con errores con relación, 02 sin relación,
     * 03 no se llevó a cabo la operación, 04 operación nominativa en factura global).
     */
    public function cancelInvoice(string $id, string $motive = '02', ?string $substitution = null, ?string $secretKey = null): array
    {
        $query = ['motive' => $motive];
        if ($substitution) {
            $query['substitution'] = $substitution;
        }
        $r = $this->http($secretKey)->withQueryParameters($query)->delete($this->base()."/invoices/{$id}");

        return $r->successful() ? $r->json() : $this->fail('cancelInvoice falló', $r);
    }

    public function downloadInvoiceXml(string $id, ?string $secretKey = null): string
    {
        $r = $this->http($secretKey)->get($this->base()."/invoices/{$id}/xml");

        return $r->successful() ? $r->body() : $this->fail('downloadInvoiceXml falló', $r);
    }

    public function downloadInvoicePdf(string $id, ?string $secretKey = null): string
    {
        $r = $this->http($secretKey)->get($this->base()."/invoices/{$id}/pdf");

        return $r->successful() ? $r->body() : $this->fail('downloadInvoicePdf falló', $r);
    }

    public function sendInvoiceByEmail(string $id, ?string $email = null, ?string $secretKey = null): array
    {
        $payload = $email ? ['email' => $email] : [];
        $r = $this->http($secretKey)->post($this->base()."/invoices/{$id}/email", $payload);

        return $r->successful() ? $r->json() : $this->fail('sendInvoiceByEmail falló', $r);
    }

    // ---- Organización / CSD (User Key) — autoservicio de certificados --------------------------

    public function getOrganization(string $organizationId): array
    {
        $r = $this->accountHttp()->get($this->base()."/organizations/{$organizationId}");

        return $r->successful() ? $r->json() : $this->fail('getOrganization falló', $r);
    }

    /**
     * Sube/renueva el CSD de una organización (autoservicio: el CSD caduca y el centro debe ser autosuficiente).
     * Recibe el contenido binario del .cer y .key + la contraseña de la llave privada.
     */
    public function uploadOrganizationCertificate(
        string $organizationId,
        string $cerContents,
        string $keyContents,
        string $password,
    ): array {
        $r = $this->accountHttp()
            ->attach('cer', $cerContents, 'csd.cer')
            ->attach('key', $keyContents, 'csd.key')
            ->put($this->base()."/organizations/{$organizationId}/certificate", [
                'password' => $password,
            ]);

        return $r->successful() ? $r->json() : $this->fail('uploadOrganizationCertificate falló', $r);
    }
}

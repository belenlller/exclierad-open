<?php

namespace App\Support;

use App\Models\Emisor;
use Illuminate\Support\Facades\Storage;

/**
 * Membrete de los impresos de caja (nota de venta, hoja del corte): la identidad de ESTA instancia
 * (instancia principal, instancia de hemodiálisis…), nunca escrita a mano.
 *
 * Manda el emisor activo YA configurado en Facturapi (razón social, RFC, domicilio fiscal, teléfono,
 * correo y logotipo); un emisor de pruebas sin organización no es identidad fiscal. Lo que falte sale
 * de la marca (config/brand.php: nombre, BRAND_LEGAL_NAME, BRAND_TAX_ID, dirección, contacto, logo).
 */
final class CajaLetterhead
{
    /** Emisor activo con organización en Facturapi, o null. */
    public static function emisor(): ?Emisor
    {
        return Emisor::where('active', true)->whereNotNull('facturapi_organization_id')->orderBy('id')->first();
    }

    /**
     * @return array{name: string, legal: string, address: string, contact: string, logo_url: ?string, accent: string}
     */
    public static function for(?Emisor $emisor): array
    {
        $b = brand();
        $legalName = $emisor?->razon_social ?: $b['legal_name'];
        $taxId = $emisor?->rfc ?: $b['tax_id'];
        $emisorAddr = $emisor ? implode(', ', array_filter([
            trim(($emisor->calle ?? '').' '.($emisor->num_ext ?? '')), $emisor->colonia, $emisor->municipio,
            $emisor->codigo_postal ? 'C.P. '.$emisor->codigo_postal : null, $emisor->estado,
        ])) : '';
        $phone = $emisor?->telefono ?: $b['contact_phone'];

        return [
            'name' => $b['clinic_name'],
            'legal' => trim($legalName.($taxId ? ' · RFC '.$taxId : ''), ' ·'),
            'address' => $emisorAddr ?: $b['address'],
            'contact' => implode(' · ', array_filter([$phone ? 'Tel. '.$phone : '', $emisor?->email ?: $b['contact_email']])),
            'logo_url' => self::emisorLogo($emisor) ?: $b['logo_url'],
            'accent' => $b['color_primary'],
        ];
    }

    private static function emisorLogo(?Emisor $emisor): ?string
    {
        if (! $emisor?->logo_path) {
            return null;
        }
        if (Storage::disk('public')->exists($emisor->logo_path)) {
            return Storage::disk('public')->url($emisor->logo_path);
        }

        return is_file(public_path(ltrim($emisor->logo_path, '/'))) ? asset(ltrim($emisor->logo_path, '/')) : null;
    }
}

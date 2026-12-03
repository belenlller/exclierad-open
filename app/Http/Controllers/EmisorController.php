<?php

namespace App\Http\Controllers;

use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Services\FacturapiClient;
use App\Models\DiscountReason;
use App\Models\Emisor;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Configuración de emisores de CFDI y **autoservicio de CSD**: cada empresa sube/renueva su propio
 * Certificado de Sello Digital sin depender de nadie (el CSD caduca — autosuficiencia desde el día 1).
 */
class EmisorController extends Controller
{
    public function index()
    {
        $emisores = Emisor::orderBy('name')->get([
            'id', 'name', 'rfc', 'razon_social', 'regimen_fiscal', 'codigo_postal',
            'calle', 'num_ext', 'num_int', 'colonia', 'municipio', 'estado', 'pais',
            'email', 'telefono', 'logo_path',
            'facturapi_organization_id', 'default_sat_product_key',
            'default_sat_unit_key', 'default_cfdi_use', 'series', 'active',
        ]);

        return Inertia::render('Emisores', [
            'emisores' => $emisores,
            'discountReasons' => DiscountReason::orderBy('sort_order')->orderBy('name')
                ->get(['id', 'name', 'active', 'sort_order']),
        ]);
    }

    public function update(Request $request, Emisor $emisor)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'rfc' => 'nullable|string|max:13',
            'razon_social' => 'nullable|string|max:255',
            'regimen_fiscal' => 'nullable|string|max:5',
            'codigo_postal' => 'nullable|string|max:5',
            'calle' => 'nullable|string|max:255',
            'num_ext' => 'nullable|string|max:30',
            'num_int' => 'nullable|string|max:30',
            'colonia' => 'nullable|string|max:255',
            'municipio' => 'nullable|string|max:255',
            'estado' => 'nullable|string|max:255',
            'pais' => 'nullable|string|max:60',
            'email' => 'nullable|email|max:255',
            'telefono' => 'nullable|string|max:30',
            'default_sat_product_key' => 'required|string|max:16',
            'default_sat_unit_key' => 'required|string|max:16',
            'default_cfdi_use' => 'required|string|max:8',
            'series' => 'nullable|string|max:25',
            'active' => 'boolean',
        ]);
        $emisor->update($validated);

        return back()->with('success', 'Emisor actualizado.');
    }

    /** Sube/renueva el CSD del emisor (cer + key + contraseña) a su organización en Facturapi. */
    public function uploadCsd(Request $request, Emisor $emisor, FacturapiClient $facturapi)
    {
        $request->validate([
            'cer' => 'required|file|max:10',   // .cer (KB)
            'key' => 'required|file|max:10',   // .key (KB)
            'password' => 'required|string',
        ]);

        if (! $emisor->facturapi_organization_id) {
            return back()->withErrors(['csd' => 'El emisor no tiene organización de Facturapi configurada.']);
        }

        try {
            $facturapi->uploadOrganizationCertificate(
                $emisor->facturapi_organization_id,
                file_get_contents($request->file('cer')->getRealPath()),
                file_get_contents($request->file('key')->getRealPath()),
                $request->string('password'),
            );

            // Sincronizar el RFC desde la organización (el CSD define el RFC del emisor).
            $org = $facturapi->getOrganization($emisor->facturapi_organization_id);
            if (! empty($org['legal']['tax_id'])) {
                $emisor->update(['rfc' => $org['legal']['tax_id']]);
            }
        } catch (BillingException $e) {
            return back()->withErrors(['csd' => $e->getMessage()]);
        }

        return back()->with('success', 'CSD cargado correctamente.');
    }
}

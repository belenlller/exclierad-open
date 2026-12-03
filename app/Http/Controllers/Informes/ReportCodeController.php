<?php

namespace App\Http\Controllers\Informes;

use App\Http\Controllers\Controller;
use App\Models\MedicalCatalog;
use App\Models\ReportCode;
use Illuminate\Http\Request;

/**
 * Buscador de códigos para ligar a plantillas y frases (cédula 125 y 142): BI-RADS vive en código
 * (App\Domain\Informes\Birads); ACR y otros catálogos del cliente, en report_codes; CIE-10 y CIE-11,
 * en medical_catalogs. El catálogo ACR lo carga el cliente
 * (php artisan informes:cargar-codigos ACR archivo.csv) porque su licencia no permite incluirlo.
 */
class ReportCodeController extends Controller
{
    public function search(Request $request)
    {
        $data = $request->validate([
            'system' => 'required|in:BIRADS,ACR,CIE10,CIE11',
            'q' => 'nullable|string|max:100',
        ]);
        $q = trim((string) ($data['q'] ?? ''));

        if ($data['system'] === 'BIRADS') {
            $rows = collect(\App\Domain\Informes\Birads::search($q))->map(fn ($r) => (object) $r);
        } elseif (in_array($data['system'], ['CIE10', 'CIE11'], true)) {
            $rows = MedicalCatalog::ofType($data['system'])
                ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('code', 'like', $q.'%')->orWhere('description', 'like', '%'.$q.'%')))
                ->orderBy('code')->limit(25)->get(['code', 'description']);
        } else {
            $rows = ReportCode::where('system', $data['system'])->where('active', true)
                ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('code', 'like', $q.'%')->orWhere('description', 'like', '%'.$q.'%')))
                ->orderBy('code')->limit(50)->get(['code', 'description']);
        }

        return response()->json([
            'results' => $rows->map(fn ($r) => ['system' => $data['system'], 'code' => $r->code, 'description' => $r->description]),
            'loaded' => $data['system'] !== 'ACR' || ReportCode::where('system', 'ACR')->exists(),
        ]);
    }
}

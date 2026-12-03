<?php

namespace App\Http\Controllers;

use App\Models\DiscountReason;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * CRUD del catálogo "Motivo de descuento" (gestionable por admin), usado en la pestaña de cobro.
 */
class DiscountReasonController extends Controller
{
    public function index()
    {
        return response()->json(
            DiscountReason::orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'active', 'sort_order'])
        );
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:discount_reasons,name',
            'sort_order' => 'nullable|integer',
        ]);
        $validated['created_by'] = Auth::id();

        return response()->json(DiscountReason::create($validated), 201);
    }

    public function update(Request $request, DiscountReason $discountReason)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255|unique:discount_reasons,name,'.$discountReason->id,
            'active' => 'boolean',
            'sort_order' => 'nullable|integer',
        ]);
        $discountReason->update($validated);

        return response()->json($discountReason);
    }

    public function destroy(DiscountReason $discountReason)
    {
        // Soft-disable en vez de borrar (puede estar referenciado por pagos).
        $discountReason->update(['active' => false]);

        return response()->json(['ok' => true]);
    }
}

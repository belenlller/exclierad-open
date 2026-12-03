<?php

namespace App\Http\Controllers\Matriz2;

use App\Domain\Matriz2\ProductivityIndex;
use App\Http\Controllers\Controller;
use App\Models\UserListPreference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Matriz 2, renglón 46: cada quien configura su índice de productividad (qué estados y de quién). */
class ProductivityIndexController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'states' => ['required', 'array', 'min:1'],
            'states.*' => [Rule::in(ProductivityIndex::STATES)],
            'scope' => ['required', Rule::in(['mine', 'unit'])],
        ]);
        UserListPreference::updateOrCreate(
            ['user_id' => $request->user()->id, 'list_key' => ProductivityIndex::PREF_KEY],
            ['columns' => ['states' => array_values(array_unique($data['states'])), 'scope' => $data['scope']]],
        );

        return response()->json(ProductivityIndex::compute($request->user(), $request->user()->scopedBranch($request->input('branch_id'))));
    }
}

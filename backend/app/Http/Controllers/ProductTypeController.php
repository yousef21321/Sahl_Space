<?php

namespace App\Http\Controllers;

use App\Models\ProductType;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ProductTypeController extends Controller
{
    public function index(Request $request)
    {
        $query = ProductType::withCount('products')->orderBy('sort_order')->orderBy('name');

        if ($request->boolean('active_only')) {
            $query->where('is_active', true);
        }

        return response()->json($query->get());
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'slug' => 'nullable|string|max:255|unique:product_types,slug',
            'kind' => 'required|in:physical,digital',
            'is_active' => 'nullable|boolean',
            'sort_order' => 'nullable|integer|min:0',
        ]);

        $validated['slug'] = $validated['slug'] ?? Str::slug($validated['name']);
        if ($validated['slug'] === '') {
            $validated['slug'] = Str::random(8);
        }

        // ensure unique slug
        $base = $validated['slug'];
        $i = 1;
        while (ProductType::where('slug', $validated['slug'])->exists()) {
            $validated['slug'] = $base . '-' . $i++;
        }

        $type = ProductType::create($validated);

        return response()->json($type, 201);
    }

    public function update(Request $request, $id)
    {
        $type = ProductType::findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'slug' => 'sometimes|string|max:255|unique:product_types,slug,' . $id,
            'kind' => 'sometimes|in:physical,digital',
            'is_active' => 'nullable|boolean',
            'sort_order' => 'nullable|integer|min:0',
        ]);

        $type->update($validated);

        return response()->json($type->fresh());
    }

    public function destroy($id)
    {
        $type = ProductType::findOrFail($id);

        if ($type->products()->exists()) {
            return response()->json(['message' => 'Cannot delete a product type that is used by products.'], 422);
        }

        $type->delete();

        return response()->json(['message' => 'Product type deleted.']);
    }
}

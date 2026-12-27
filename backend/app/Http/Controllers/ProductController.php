<?php

namespace App\Http\Controllers;

use App\Jobs\SyncStoxProductJob;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\MainCategory;
use App\Models\ProductType;
use App\Services\ImageOptimizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        $query = Product::with(['images', 'inventory', 'reviews', 'variants.images', 'mainCategory', 'digitalFiles', 'productTypeRef']);

        if ($request->main_category_id) {
            $query->where('main_category_id', $request->main_category_id);
        }

        if ($request->product_type_id) {
            $query->where('product_type_id', $request->product_type_id);
        }

        if ($request->product_type) {
            $query->where('product_type', $request->product_type);
        }

        if ($request->status === 'all') {
            // Admin: no status filter
        } elseif ($request->status) {
            $query->where('status', $request->status);
        } else {
            // Public: only show published products
            $query->where('status', 'published');
        }

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $synonymMap = [
                'خشب' => ['wood', 'wooden', 'mdf'],
                'أكريليك' => ['acrylic'],
                'اكريليك' => ['acrylic'],
                'ليزر' => ['laser', 'laser_cut'],
                'قص ليزر' => ['laser_cut', 'laser'],
                'سي ان سي' => ['cnc'],
                'رقمي' => ['digital'],
                'رقمى' => ['digital'],
                'فيزيائي' => ['physical'],
                'فيزيائى' => ['physical'],
                'مادي' => ['physical'],
                'لوحة' => ['tableau', 'wall', 'art'],
                'لوحه' => ['tableau', 'wall', 'art'],
                'خريطة' => ['map', 'global', 'world'],
                'خريطه' => ['map', 'global', 'world'],
                'اسلامي' => ['islamic', 'calligraphy', 'allah'],
                'إسلامي' => ['islamic', 'calligraphy', 'allah'],
                'شجرة' => ['tree', 'botanical', 'monstera'],
                'شجره' => ['tree', 'botanical', 'monstera'],
                'ديكور' => ['decor', 'wall', 'home'],
                'مصباح' => ['lamp', 'prism', 'light'],
                'اضاءة' => ['lamp', 'prism', 'light'],
                'إضاءة' => ['lamp', 'prism', 'light'],
                'ساعة' => ['clock', 'chrono'],
                'ساعه' => ['clock', 'chrono'],
                'جبل' => ['alpine', 'mountain'],
                'جبال' => ['alpine', 'mountain'],
                'نبات' => ['monstera', 'botanical', 'leaf'],
                'تجاري' => ['commercial'],
                'شخصي' => ['personal'],
            ];

            $terms = [$search];
            $lowerSearch = mb_strtolower($search, 'UTF-8');
            foreach ($synonymMap as $ar => $enList) {
                if (str_contains($lowerSearch, $ar)) {
                    foreach ($enList as $en) {
                        $terms[] = $en;
                    }
                }
            }
            $terms = array_values(array_unique($terms));

            $query->where(function ($q) use ($terms) {
                foreach ($terms as $term) {
                    $like = "%{$term}%";
                    $q->orWhere('name', 'like', $like)
                        ->orWhere('slug', 'like', $like)
                        ->orWhere('description', 'like', $like)
                        ->orWhere('material', 'like', $like)
                        ->orWhere('manufacturing_method', 'like', $like)
                        ->orWhere('product_type', 'like', $like)
                        ->orWhere('design_file_path', 'like', $like)
                        ->orWhereRaw('LOWER(CAST(tags AS CHAR)) LIKE ?', [mb_strtolower($like, 'UTF-8')])
                        ->orWhereRaw('LOWER(CAST(digital_specs AS CHAR)) LIKE ?', [mb_strtolower($like, 'UTF-8')])
                        ->orWhereHas('mainCategory', function ($cq) use ($like) {
                            $cq->where('name', 'like', $like);
                        })
                        ->orWhereHas('variants', function ($vq) use ($like) {
                            $vq->where('name', 'like', $like);
                        })
                        ->orWhereHas('digitalFiles', function ($dfq) use ($like) {
                            $dfq->where('file_url', 'like', $like);
                        });
                }
            });
        }

        if ($request->filled('material')) {
            $mat = strtolower(trim((string) $request->material));
            $query->whereRaw('LOWER(material) = ?', [$mat]);
        }

        if ($request->filled('manufacturing_method')) {
            $method = strtolower(trim((string) $request->manufacturing_method));
            $query->whereRaw('LOWER(manufacturing_method) = ?', [$method]);
        }

        if ($request->filled('file_format')) {
            $fmt = strtolower(trim((string) $request->file_format));
            $query->where('product_type', 'digital')
                ->where(function ($q) use ($fmt) {
                    $q->whereRaw('LOWER(design_file_path) LIKE ?', ["%.{$fmt}"])
                        ->orWhereHas('digitalFiles', function ($dfq) use ($fmt) {
                            $dfq->whereRaw('LOWER(file_url) LIKE ?', ["%.{$fmt}"]);
                        })
                        ->orWhereRaw('LOWER(CAST(digital_specs AS CHAR)) LIKE ?', ['%"' . $fmt . '"%']);
                });
        }

        if ($request->filled('license_type')) {
            $lic = strtolower(trim((string) $request->license_type));
            $query->where('product_type', 'digital')
                ->where(function ($q) use ($lic) {
                    $q->whereHas('digitalFiles', function ($dfq) use ($lic) {
                        $dfq->whereRaw('LOWER(license_type) = ?', [$lic]);
                    })
                    ->orWhereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(digital_specs, '$.license_type'))) = ?", [$lic]);

                    if ($lic === 'commercial') {
                        $q->orWhere(function ($sub) {
                            $sub->whereDoesntHave('digitalFiles')
                                ->where(function ($s2) {
                                    $s2->whereNull('digital_specs')
                                       ->orWhereRaw("JSON_EXTRACT(digital_specs, '$.license_type') IS NULL");
                                });
                        });
                    }
                });
        }

        if ($request->filled('size')) {
            $size = strtolower(trim((string) $request->size));
            if ($size === 'small') {
                $query->where(function ($q) {
                    $q->where('description', 'REGEXP', '(2[0-9]|3[0-9]|4[0-9]|50)[[:space:]]*[xX×]')
                      ->orWhereRaw("LOWER(CAST(digital_specs AS CHAR)) REGEXP '(2[0-9]|3[0-9]|4[0-9]|50)[[:space:]]*[xX×]'")
                      ->orWhere('description', 'like', '%small%');
                });
            } elseif ($size === 'medium') {
                $query->where(function ($q) {
                    $q->where('description', 'REGEXP', '(5[1-9]|[6-9][0-9]|100)[[:space:]]*[xX×]')
                      ->orWhereRaw("LOWER(CAST(digital_specs AS CHAR)) REGEXP '(5[1-9]|[6-9][0-9]|100)[[:space:]]*[xX×]'")
                      ->orWhere('description', 'like', '%medium%');
                });
            } elseif ($size === 'large') {
                $query->where(function ($q) {
                    $q->where('description', 'REGEXP', '(1[0-9]{2}|2[0-9]{2})[[:space:]]*[xX×]')
                      ->orWhereRaw("LOWER(CAST(digital_specs AS CHAR)) REGEXP '(1[0-9]{2}|2[0-9]{2})[[:space:]]*[xX×]'")
                      ->orWhere('description', 'like', '%large%');
                });
            } else {
                $likeSize = "%{$size}%";
                $query->where(function ($q) use ($likeSize) {
                    $q->where('description', 'like', $likeSize)
                      ->orWhereRaw('LOWER(CAST(digital_specs AS CHAR)) LIKE ?', [$likeSize])
                      ->orWhereHas('variants', function ($vq) use ($likeSize) {
                          $vq->where('name', 'like', $likeSize);
                      });
                });
            }
        }

        if ($request->tag) {
            $query->whereJsonContains('tags', $request->tag);
        }

        $sort = (string) $request->input('sort', 'newest');
        switch ($sort) {
            case 'price_asc':
                $query->orderBy('price_egp', 'asc');
                break;
            case 'price_desc':
                $query->orderBy('price_egp', 'desc');
                break;
            case 'rating':
                $query->orderByDesc('star_rating')->orderByDesc('sold_count');
                break;
            case 'bestselling':
                $query->orderByDesc('sold_count')->orderByDesc('star_rating');
                break;
            case 'newest':
            default:
                $query->orderByDesc('id');
                break;
        }

        return response()->json($query->paginate($request->per_page ?? 20));
    }

    public function show($slug)
    {
        $product = Product::with([
            'images', 'inventory', 'digitalFiles', 'licenseAgreements',
            'reviews.user', 'analytics', 'variants.images', 'mainCategory', 'productTypeRef',
        ])->where('slug', $slug)->firstOrFail();

        return response()->json($product);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'slug' => 'required|string|max:255|unique:products',
            'description' => 'nullable|string',
            'product_type' => 'nullable|string|max:100',
            'product_type_id' => 'nullable|exists:product_types,id',
            'main_category_id' => 'nullable|exists:main_categories,id',
            'price_egp' => 'nullable|numeric|min:0',
            'price_usd' => 'nullable|numeric|min:0',
            'fake_price_egp' => 'nullable|numeric|min:0',
            'fake_price_usd' => 'nullable|numeric|min:0',
            'cost' => 'nullable|numeric|min:0',
            'status' => 'nullable|string|max:50',
            'publish_date' => 'nullable|date',
            'country_availability' => 'nullable|string',
            'material' => 'nullable|string|max:100',
            'manufacturing_method' => 'nullable|string|max:100',
            'digital_specs' => 'nullable',
            'type_sample' => 'nullable|string|max:100',
            'star_rating' => 'nullable|numeric|min:0|max:5',
            'sold_count' => 'nullable|integer|min:0',
            'sku' => 'nullable|string|max:100',
            'images' => 'nullable|array|max:10',
            'images.*' => 'file|mimes:jpg,jpeg,png,webp,gif|max:5120',
        ]);

        $sku = $validated['sku'] ?? null;
        $imageFiles = $validated['images'] ?? [];
        unset($validated['sku'], $validated['images']);
        if (isset($validated['digital_specs']) && is_string($validated['digital_specs'])) {
            $decoded = json_decode($validated['digital_specs'], true);
            $validated['digital_specs'] = is_array($decoded) ? $decoded : null;
        }

        // Resolve product type: prefer product_type_id, keep product_type as kind for backward compat
        if (!empty($validated['product_type_id'])) {
            $pt = ProductType::find($validated['product_type_id']);
            if ($pt) {
                $validated['product_type'] = $pt->kind;
            }
        }
        if (empty($validated['product_type'])) {
            $validated['product_type'] = 'physical';
        }
        if (!in_array($validated['product_type'], ['physical', 'digital'])) {
            $matched = ProductType::where('slug', $validated['product_type'])->first();
            $validated['product_type'] = $matched ? $matched->kind : 'physical';
            if ($matched && empty($validated['product_type_id'])) {
                $validated['product_type_id'] = $matched->id;
            }
        }

        $product = Product::create($validated);

        if ($product->product_type === 'physical' && $sku) {
            $product->inventory()->create([
                'sku' => $sku,
                'stock_quantity' => 0,
            ]);
        }

        $storedImageUrls = [];
        $optimizer = app(ImageOptimizer::class);

        foreach ($imageFiles as $index => $file) {
            $path = $optimizer->optimizeUploadedFile($file, "products/{$product->id}");
            $product->images()->create([
                'image_url' => $path,
                'sort_order' => $index,
            ]);
            $storedImageUrls[] = $path;
        }

        if ($product->product_type === 'physical') {
            $dispatchSku = $sku ?: $product->slug;
            SyncStoxProductJob::dispatch($product->id, $dispatchSku, $storedImageUrls);
        }

        return response()->json(['product' => $product->load('images', 'inventory')], 201);
    }

    public function update(Request $request, $id)
    {
        $product = Product::findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'slug' => 'sometimes|string|max:255|unique:products,slug,'.$id,
            'description' => 'nullable|string',
            'product_type' => 'nullable|string|max:100',
            'product_type_id' => 'nullable|exists:product_types,id',
            'main_category_id' => 'nullable|exists:main_categories,id',
            'price_egp' => 'nullable|numeric|min:0',
            'price_usd' => 'nullable|numeric|min:0',
            'fake_price_egp' => 'nullable|numeric|min:0',
            'fake_price_usd' => 'nullable|numeric|min:0',
            'cost' => 'nullable|numeric|min:0',
            'status' => 'nullable|string|max:50',
            'publish_date' => 'nullable|date',
            'country_availability' => 'nullable|string',
            'material' => 'nullable|string|max:100',
            'manufacturing_method' => 'nullable|string|max:100',
            'digital_specs' => 'nullable',
            'type_sample' => 'nullable|string|max:100',
            'star_rating' => 'nullable|numeric|min:0|max:5',
            'sold_count' => 'nullable|integer|min:0',
            'sku' => 'nullable|string|max:100',
        ]);

        $sku = $validated['sku'] ?? null;
        unset($validated['sku']);
        if (isset($validated['digital_specs']) && is_string($validated['digital_specs'])) {
            $decoded = json_decode($validated['digital_specs'], true);
            $validated['digital_specs'] = is_array($decoded) ? $decoded : null;
        }

        if (array_key_exists('product_type_id', $validated)) {
            if (!empty($validated['product_type_id'])) {
                $pt = ProductType::find($validated['product_type_id']);
                if ($pt) {
                    $validated['product_type'] = $pt->kind;
                }
            } else {
                $validated['product_type_id'] = null;
            }
        }
        if (!empty($validated['product_type']) && !in_array($validated['product_type'], ['physical', 'digital'])) {
            $matched = ProductType::where('slug', $validated['product_type'])->first();
            $validated['product_type'] = $matched ? $matched->kind : 'physical';
            if ($matched && empty($validated['product_type_id'])) {
                $validated['product_type_id'] = $matched->id;
            }
        }

        $product->update($validated);

        if ($product->product_type === 'physical' && $sku !== null) {
            $product->inventory()->updateOrCreate(
                ['product_id' => $product->id],
                ['sku' => $sku]
            );
        }

        return response()->json($product->load('images', 'inventory'));
    }

    public function destroy($id)
    {
        Product::findOrFail($id)->delete();

        return response()->json(['message' => 'Product deleted.']);
    }

    public function uploadImage(Request $request, $id)
    {
        $product = Product::findOrFail($id);

        $request->validate([
            'image' => 'required|file|mimes:jpg,jpeg,png,webp,gif|max:5120',
            'sort_order' => 'nullable|integer|min:0',
        ]);

        $optimizer = app(ImageOptimizer::class);
        $path = $optimizer->optimizeUploadedFile($request->file('image'), "products/{$product->id}");

        $image = $product->images()->create([
            'image_url' => $path,
            'sort_order' => $request->input('sort_order', 0),
        ]);

        $this->syncImagesToStox($product);

        return response()->json($image, 201);
    }

    public function reorderImages(Request $request, $id)
    {
        $product = Product::findOrFail($id);

        $request->validate([
            'image_ids' => 'required|array',
            'image_ids.*' => 'integer|exists:product_images,id',
        ]);

        foreach ($request->image_ids as $index => $imageId) {
            ProductImage::where('id', $imageId)
                ->where('product_id', $product->id)
                ->update(['sort_order' => $index]);
        }

        $this->syncImagesToStox($product);

        return response()->json(['message' => 'Images reordered.']);
    }

    public function destroyImage($id, $imageId)
    {
        $product = Product::findOrFail($id);
        $image = $product->images()->findOrFail($imageId);

        if (Storage::disk('public')->exists($image->image_url)) {
            Storage::disk('public')->delete($image->image_url);
        }

        $image->delete();

        $this->syncImagesToStox($product);

        return response()->json(['message' => 'Image deleted.']);
    }

    public function updateInventory(Request $request, $id)
    {
        $product = Product::findOrFail($id);

        $validated = $request->validate([
            'sku' => 'required|string|max:100|unique:inventory,sku,'.($product->inventory?->id ?? 'NULL').',id',
            'stock_quantity' => 'nullable|integer|min:0',
            'low_stock_alert' => 'nullable|integer|min:0',
            'warehouse_location' => 'nullable|string|max:255',
        ]);

        $inventory = $product->inventory()->updateOrCreate(
            ['product_id' => $product->id],
            $validated
        );

        return response()->json(['inventory' => $inventory]);
    }

    public function addDigitalFile(Request $request, $id)
    {
        $product = Product::findOrFail($id);

        $validated = $request->validate([
            'file_url' => 'required|string|max:500',
            'version' => 'nullable|string|max:50',
            'max_downloads' => 'nullable|integer|min:1',
            'link_expiry_days' => 'nullable|integer|min:1',
            'license_type' => 'required|in:personal,commercial,extended',
        ]);

        $file = $product->digitalFiles()->create($validated);

        return response()->json($file, 201);
    }

    private function syncImagesToStox(Product $product): void
    {
        if ($product->product_type !== 'physical' || ! $product->stox_product_id) {
            return;
        }

        SyncStoxProductJob::dispatch($product->id);
    }
}

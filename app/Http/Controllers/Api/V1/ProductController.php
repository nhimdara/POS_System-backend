<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    /**
     * List menu products with optional category, search, active, and low-stock filters.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Product::with('category:id,name')->orderBy('id');

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->integer('category_id'));
        }

        if ($request->filled('search')) {
            $term = '%'.strtolower($request->string('search')->toString()).'%';
            $query->where(function ($q) use ($term): void {
                $q->whereRaw('LOWER(name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(sku) LIKE ?', [$term]);
            });
        }

        if ($request->boolean('active_only')) {
            $query->where('is_active', true);
        }

        if ($request->boolean('low_stock')) {
            $query->whereColumn('stock_qty', '<=', 'low_stock_limit');
        }

        $products = $query->get()->map(fn (Product $product) => $this->formatProduct($product));

        return response()->json([
            'data' => $products,
        ]);
    }

    /**
     * Create a new menu product (Admin only).
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'sku' => ['required', 'string', 'max:50', 'unique:products,sku'],
            'name' => ['required', 'string', 'max:150'],
            'price' => ['required', 'numeric', 'min:0'],
            'stock_qty' => ['sometimes', 'integer', 'min:0'],
            'low_stock_limit' => ['sometimes', 'integer', 'min:0'],
            'image_url' => ['nullable', 'string', 'max:255'],
            'image' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        unset($validated['image']);

        if ($request->hasFile('image')) {
            /** @var UploadedFile $file */
            $file = $request->file('image');
            $validated['image_url'] = $this->storeImageFile($file);
        }

        $product = Product::create($validated)->load('category:id,name');

        return response()->json([
            'message' => 'Product created successfully.',
            'data' => $this->formatProduct($product),
        ], 201);
    }

    /**
     * Show a single product.
     */
    public function show(Product $product): JsonResponse
    {
        $product->load('category:id,name');

        return response()->json([
            'data' => $this->formatProduct($product),
        ]);
    }

    /**
     * Update an existing product (Admin only).
     */
    public function update(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['sometimes', 'integer', 'exists:categories,id'],
            'sku' => ['sometimes', 'string', 'max:50', Rule::unique('products', 'sku')->ignore($product->id)],
            'name' => ['sometimes', 'string', 'max:150'],
            'price' => ['sometimes', 'numeric', 'min:0'],
            'stock_qty' => ['sometimes', 'integer', 'min:0'],
            'low_stock_limit' => ['sometimes', 'integer', 'min:0'],
            'image_url' => ['nullable', 'string', 'max:255'],
            'image' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'remove_image' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $removeImage = $request->boolean('remove_image');
        unset($validated['image'], $validated['remove_image']);

        $previousImage = $product->image_url;

        if ($request->hasFile('image')) {
            /** @var UploadedFile $file */
            $file = $request->file('image');
            $validated['image_url'] = $this->storeImageFile($file);
            $this->deleteStoredImage($previousImage);
        } elseif ($removeImage) {
            $validated['image_url'] = null;
            $this->deleteStoredImage($previousImage);
        } elseif (array_key_exists('image_url', $validated) && $validated['image_url'] !== $previousImage) {
            $this->deleteStoredImage($previousImage);
        }

        $product->update($validated);
        $product->load('category:id,name');

        return response()->json([
            'message' => 'Product updated successfully.',
            'data' => $this->formatProduct($product),
        ]);
    }

    /**
     * Upload or replace a product's image file (Admin only).
     */
    public function uploadImage(Request $request, Product $product): JsonResponse
    {
        $request->validate([
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('image');
        $newPath = $this->storeImageFile($file);

        $previousImage = $product->image_url;
        $product->update(['image_url' => $newPath]);
        $this->deleteStoredImage($previousImage);

        $product->load('category:id,name');

        return response()->json([
            'message' => 'Product image uploaded successfully.',
            'data' => $this->formatProduct($product),
        ]);
    }

    /**
     * Remove a product's image file and clear image_url (Admin only).
     */
    public function deleteImage(Product $product): JsonResponse
    {
        $previousImage = $product->image_url;
        $product->update(['image_url' => null]);
        $this->deleteStoredImage($previousImage);

        $product->load('category:id,name');

        return response()->json([
            'message' => 'Product image removed successfully.',
            'data' => $this->formatProduct($product),
        ]);
    }

    /**
     * Delete a product if it has no order history (Admin only).
     */
    public function destroy(Product $product): JsonResponse
    {
        if ($product->orderItems()->exists()) {
            return response()->json([
                'message' => 'Cannot delete product with existing order history. Set is_active to false instead.',
            ], 409);
        }

        $previousImage = $product->image_url;
        $product->delete();
        $this->deleteStoredImage($previousImage);

        return response()->json([
            'message' => 'Product deleted successfully.',
        ]);
    }

    /**
     * Format product payload consistently for API responses.
     *
     * @return array<string, mixed>
     */
    private function formatProduct(Product $product): array
    {
        return [
            'id' => $product->id,
            'category_id' => $product->category_id,
            'category' => $product->category ? [
                'id' => $product->category->id,
                'name' => $product->category->name,
            ] : null,
            'sku' => $product->sku,
            'name' => $product->name,
            'price' => $product->price,
            'stock_qty' => $product->stock_qty,
            'low_stock_limit' => $product->low_stock_limit,
            'is_low_stock' => $product->stock_qty <= $product->low_stock_limit,
            'image_url' => $this->resolvePublicImageUrl($product->image_url),
            'is_active' => $product->is_active,
        ];
    }

    private function storeImageFile(UploadedFile $file): string
    {
        $ext = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'webp');
        $safeExt = in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) ? $ext : 'webp';
        $filename = Str::uuid()->toString().'.'.$safeExt;

        $path = $file->storeAs('products', $filename, 'public');

        return '/storage/'.ltrim((string) $path, '/');
    }

    private function deleteStoredImage(?string $imageUrl): void
    {
        if (! $imageUrl) {
            return;
        }

        $path = parse_url($imageUrl, PHP_URL_PATH);
        if (! is_string($path)) {
            return;
        }

        $prefix = '/storage/';
        $pos = strpos($path, $prefix);
        if ($pos === false) {
            return;
        }

        $relativePath = ltrim(substr($path, $pos + strlen($prefix)), '/');
        if ($relativePath === '' || ! str_starts_with($relativePath, 'products/')) {
            return;
        }

        if (Storage::disk('public')->exists($relativePath)) {
            Storage::disk('public')->delete($relativePath);
        }
    }

    private function resolvePublicImageUrl(?string $imageUrl): ?string
    {
        if (! $imageUrl) {
            return null;
        }

        if (str_starts_with($imageUrl, '/storage/')) {
            return url($imageUrl);
        }

        return $imageUrl;
    }
}

<?php

namespace App\Http\Controllers;

use App\Http\Requests\Admin\UpdateProductRequest;
use App\Http\Requests\Porducts\StoreProductsRequest;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\ProductResource;
use App\Models\Categories;
use App\Models\Product;
use Illuminate\Support\Facades\Storage;

class ProductController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $categories = Categories::with(['products' => fn ($query) => $query->where('is_available', true)->where(fn ($query) => $query->whereNull('store_id')->orWhereHas('store', fn ($store) => $store->where('status', 'active'))), 'products.store'])->get();
        $featureedProducts = $categories->flatMap(function ($category) {
            return $category->products;
        })->take(10);

        return response()->json([
            'categories' => CategoryResource::collection($categories),
            'featured_products' => ProductResource::collection($featureedProducts),

        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(StoreProductsRequest $request)
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreProductsRequest $request)
    {
        $data = $request->validated();
        $data['is_available'] = $data['is_available'] ?? true;
        if ($request->hasFile('image')) {
            $imagePath = $request->file('image')->store('products', 'public');
            $data['image'] = $imagePath;
        }
        $product = Product::create($data);
        $product->inventoryAdjustments()->create([
            'changed_by_user_id' => $request->user()->id,
            'previous_stock' => 0,
            'new_stock' => $product->stock,
            'change_amount' => $product->stock,
            'reason' => 'Initial inventory',
        ]);

        return new ProductResource($product);
    }

    /**
     * Display the specified resource.
     */
    public function show(Product $product)
    {
        return new ProductResource($product->load('category'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateProductRequest $request, Product $product)
    {
        $data = $request->validated();
        $reason = $data['inventory_reason'] ?? null;
        unset($data['inventory_reason']);
        $oldStock = $product->stock;
        if ($request->hasFile('image')) {
            $this->deleteLocalImage($product->image);
            $data['image'] = $request->file('image')->store('products', 'public');
        }
        $product->update($data);
        if (isset($data['stock']) && $oldStock !== (int) $product->stock) {
            $product->inventoryAdjustments()->create([
                'changed_by_user_id' => $request->user()->id,
                'previous_stock' => $oldStock,
                'new_stock' => $product->stock,
                'change_amount' => $product->stock - $oldStock,
                'reason' => $reason ?? 'Admin stock adjustment',
            ]);
        }

        return new ProductResource($product->refresh());
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Product $product)
    {
        if ($product->cartItems()->exists()) {
            return response()->json(['message' => 'Remove this product from active carts before deleting it.'], 409);
        }
        $image = $product->image;
        $product->delete();
        $this->deleteLocalImage($image);

        return response()->json(['message' => 'Product deleted successfully.']);
    }

    private function deleteLocalImage(?string $image): void
    {
        if ($image && ! str_starts_with($image, 'http')) {
            Storage::disk('public')->delete($image);
        }
    }
}

<?php

namespace App\Http\Controllers;

use App\Http\Requests\Admin\UpdateProductRequest;
use App\Http\Requests\Porducts\StoreProductsRequest;
use App\Models\Categories;
use App\Models\InventoryAdjustment;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class AdminCatalogController extends Controller
{
    public function products(Request $request)
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'integer', 'exists:categories,id'],
            'stock' => ['nullable', 'in:low,out'],
            'edit' => ['nullable', 'integer', 'exists:products,id'],
        ]);
        $products = Product::with(['category:id,name', 'store:id,name'])->latest()
            ->when($filters['q'] ?? null, fn ($query, $term) => $query->where('name', 'like', "%{$term}%"))
            ->when($filters['category'] ?? null, fn ($query, $id) => $query->where('category_id', $id))
            ->when(($filters['stock'] ?? null) === 'out', fn ($query) => $query->where('stock', 0))
            ->when(($filters['stock'] ?? null) === 'low', fn ($query) => $query->whereBetween('stock', [1, 5]))
            ->paginate(15)->withQueryString();

        return view('admin.products.index', [
            'products' => $products,
            'categories' => Categories::orderBy('name')->get(['id', 'name']),
            'filters' => $filters,
            'editing' => isset($filters['edit']) ? Product::find($filters['edit']) : null,
            'adjustments' => InventoryAdjustment::with(['product:id,name', 'changedBy:id,name'])->latest()->limit(12)->get(),
        ]);
    }

    public function store(StoreProductsRequest $request)
    {
        $data = $request->validated();
        $data['is_featured'] = $request->boolean('is_featured');
        $data['is_available'] = $request->boolean('is_available');
        if ($request->hasFile('image_file')) {
            $data['image'] = $request->file('image_file')->store('products', 'public');
        }
        unset($data['image_file']);
        $product = Product::create($data);
        $product->inventoryAdjustments()->create([
            'changed_by_user_id' => $request->user()->id,
            'previous_stock' => 0,
            'new_stock' => $product->stock,
            'change_amount' => $product->stock,
            'reason' => 'Initial inventory',
        ]);

        return redirect()->route('admin.products.index')->with('success', 'Product created successfully.');
    }

    public function update(UpdateProductRequest $request, Product $product)
    {
        $data = $request->validated();
        $reason = $data['inventory_reason'] ?? null;
        unset($data['inventory_reason']);
        $oldStock = $product->stock;
        $data['is_featured'] = $request->boolean('is_featured');
        $data['is_available'] = $request->boolean('is_available');
        if ($request->hasFile('image_file')) {
            $this->deleteLocalImage($product->image);
            $data['image'] = $request->file('image_file')->store('products', 'public');
        } elseif (empty($data['image'])) {
            unset($data['image']);
        }
        unset($data['image_file']);
        $product->update($data);
        if ($oldStock !== (int) $product->stock) {
            $product->inventoryAdjustments()->create([
                'changed_by_user_id' => $request->user()->id,
                'previous_stock' => $oldStock,
                'new_stock' => $product->stock,
                'change_amount' => $product->stock - $oldStock,
                'reason' => $reason,
            ]);
        }

        return redirect()->route('admin.products.index')->with('success', 'Product and stock updated.');
    }

    public function destroy(Product $product)
    {
        if ($product->cartItems()->whereHas('cart', fn ($query) => $query->where('status', 'active'))->exists()) {
            return back()->withErrors(['product' => 'This product is in an active customer cart. Remove it from those carts before deleting it.']);
        }

        $image = $product->image;
        $product->delete();
        $this->deleteLocalImage($image);

        return redirect()->route('admin.products.index')->with('success', 'Product deleted. Past order records keep their saved product details.');
    }

    public function categories()
    {
        return view('admin.categories.index', ['categories' => Categories::withCount('products')->orderBy('name')->get()]);
    }

    public function storeCategory(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:categories,name'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);
        Categories::create($data);

        return redirect()->route('admin.categories.index')->with('success', 'Category created successfully.');
    }

    public function updateCategory(Request $request, Categories $category)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:categories,name,'.$category->id],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);
        $category->update($data);

        return redirect()->route('admin.categories.index')->with('success', 'Category updated.');
    }

    public function destroyCategory(Categories $category)
    {
        if ($category->products()->exists()) {
            return back()->withErrors(['category' => 'This category still has products. Move or delete those products first.']);
        }
        $category->delete();

        return redirect()->route('admin.categories.index')->with('success', 'Category deleted.');
    }

    public function customers(Request $request)
    {
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $customers = User::where('role', 'customer')->withCount('orders')->withSum('orders', 'total_amount')
            ->when($filters['q'] ?? null, fn ($query, $term) => $query->where(fn ($query) => $query
                ->where('name', 'like', "%{$term}%")
                ->orWhere('email', 'like', "%{$term}%")
                ->orWhere('phone', 'like', "%{$term}%")))
            ->latest()->paginate(20)->withQueryString();

        return view('admin.customers.index', compact('customers', 'filters'));
    }

    public function promotions()
    {
        return view('admin.promotions.index', ['promotions' => Promotion::latest()->get()]);
    }

    public function storePromotion(Request $request)
    {
        $data = $request->validate([
            'image' => ['required_without:image_url', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'image_url' => ['required_without:image', 'nullable', 'url', 'max:2048'],
            'link_url' => ['nullable', 'url', 'max:2048'],
            'ends_at' => ['nullable', 'date', 'after:now'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $data['image'] = $request->hasFile('image')
            ? $request->file('image')->store('promotions', 'public')
            : $data['image_url'];
        unset($data['image_url']);
        $data['is_active'] = $request->boolean('is_active');
        Promotion::create($data);

        return redirect()->route('admin.promotions.index')->with('success', 'Promotion created.');
    }

    public function updatePromotion(Request $request, Promotion $promotion)
    {
        $data = $request->validate([
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'link_url' => ['nullable', 'url', 'max:2048'],
            'ends_at' => ['nullable', 'date'],
            'is_active' => ['required', 'boolean'],
        ]);
        if ($request->hasFile('image')) {
            $this->deleteLocalImage($promotion->image);
            $data['image'] = $request->file('image')->store('promotions', 'public');
        } else {
            unset($data['image']);
        }
        $promotion->update($data);

        return redirect()->route('admin.promotions.index')->with('success', 'Promotion updated.');
    }

    public function destroyPromotion(Promotion $promotion)
    {
        $image = $promotion->image;
        $promotion->delete();
        $this->deleteLocalImage($image);

        return redirect()->route('admin.promotions.index')->with('success', 'Promotion deleted.');
    }

    private function deleteLocalImage(?string $image): void
    {
        if ($image && ! str_starts_with($image, 'http')) {
            Storage::disk('public')->delete($image);
        }
    }
}

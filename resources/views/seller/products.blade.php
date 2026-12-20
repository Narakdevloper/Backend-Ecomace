@extends('seller.layout')
@section('title', 'Products & inventory')
@section('content')
<div class="heading"><div><h1>Products &amp; inventory</h1><div class="muted">Manage only products owned by {{ $store->name }}.</div></div></div>
<section class="panel">
    <h2>Add product</h2>
    <form method="post" enctype="multipart/form-data" action="{{ route('seller.products.store') }}">
        @csrf
        <div class="form-grid">
            <label>Product name<input class="field" name="name" required maxlength="255"></label>
            <label>Price ($)<input class="field" type="number" name="price" min="0" step="0.01" required></label>
            <label>Opening stock<input class="field" type="number" name="stock" min="0" required></label>
            <label>Category<select class="field" name="category_id" required>@foreach($categories as $category)<option value="{{ $category->id }}">{{ $category->name }}</option>@endforeach</select></label>
            <label>Product photo<input class="field" type="file" name="image_file" accept="image/*"></label>
            <label>Or image URL<input class="field" type="url" name="image" placeholder="https://..."></label>
            <label>Description<input class="field" name="description" required maxlength="1000"></label>
        </div>
        <p><button class="btn">Add product</button></p>
    </form>
</section>
<section class="panel">
    <h2>Your catalog</h2>
    <div class="table-wrap"><table>
        <thead><tr><th>Product</th><th>Category</th><th>Price</th><th>Stock</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>
        @forelse($products as $product)
            <tr>
                <td>
                    @php($productImage = $product->image ? (str_starts_with($product->image, 'http') ? $product->image : \Illuminate\Support\Facades\Storage::disk('public')->url($product->image)) : null)
                    <div class="product-cell">
                        @if($productImage)
                            <img class="product-thumb" src="{{ $productImage }}" alt="{{ $product->name }}" onerror="this.style.display='none';this.nextElementSibling.style.display='grid'">
                            <span class="product-placeholder" style="display:none" aria-hidden="true">▧</span>
                        @else
                            <span class="product-placeholder" aria-hidden="true">▧</span>
                        @endif
                        <div><strong>{{ $product->name }}</strong><span class="muted product-description">{{ $product->description }}</span></div>
                    </div>
                </td>
                <td>{{ $product->category?->name ?? '—' }}</td>
                <td>${{ number_format($product->price, 2) }}</td>
                <td>{{ $product->stock }}</td>
                <td><span class="badge {{ $product->is_available ? 'delivered' : 'cancelled' }}">{{ $product->is_available ? 'active' : 'hidden' }}</span></td>
                <td>
                    <details>
                        <summary class="btn secondary">Edit</summary>
                        <form method="post" enctype="multipart/form-data" action="{{ route('seller.products.update', $product) }}" style="min-width:280px;padding:12px">
                            @csrf @method('PATCH')
                            <label>Name<input class="field" name="name" value="{{ $product->name }}" required></label>
                            <label>Description<input class="field" name="description" value="{{ $product->description }}" required></label>
                            <label>Price<input class="field" type="number" name="price" value="{{ $product->price }}" min="0" step="0.01" required></label>
                            <label>Stock<input class="field" type="number" name="stock" value="{{ $product->stock }}" min="0" required></label>
                            <label>Category<select class="field" name="category_id" required>@foreach($categories as $category)<option value="{{ $category->id }}" @selected($category->id === $product->category_id)>{{ $category->name }}</option>@endforeach</select></label>
                            <label>Replace product photo<input class="field" type="file" name="image_file" accept="image/*"></label>
                            <label>Or image URL<input class="field" type="url" name="image" value="{{ str_starts_with($product->image ?? '', 'http') ? $product->image : '' }}"></label>
                            <label>Inventory note<input class="field" name="inventory_reason" value="Seller product update"></label>
                            <button class="btn">Save changes</button>
                        </form>
                    </details>
                    @if($product->is_available)
                        <form method="post" action="{{ route('seller.products.destroy', $product) }}" style="display:inline" onsubmit="return confirm('Hide this product from sale?')">@csrf @method('DELETE')<button class="btn danger">Hide</button></form>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="6" class="muted">No products yet.</td></tr>
        @endforelse
        </tbody>
    </table></div>
    <div class="pagination">{{ $products->links() }}</div>
</section>
@endsection

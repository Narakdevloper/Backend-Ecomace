<?php

namespace App\Http\Controllers;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CartController extends Controller
{
    // GET /api/cart
    public function show(Request $request): JsonResponse
    {
        return $this->cartResponse($this->activeCart($request));
    }

    // POST /api/cart/items   { product_id, quantity? }
    public function addItem(Request $request): JsonResponse
    {
        $data = $request->validate([
            'product_id' => 'required|integer|exists:products,id',
            'quantity' => 'sometimes|integer|min:1|max:99',
        ]);
        $qty = $data['quantity'] ?? 1;

        $product = Product::findOrFail($data['product_id']);

        if (! $product->is_available) {
            return $this->error('This product is not available', 422);
        }

        $cart = $this->activeCart($request);

        // Same product added again -> increase quantity, never a 2nd row.
        $item = $cart->items()->where('product_id', $product->id)->first();
        $newQty = ($item?->quantity ?? 0) + $qty;

        if ($newQty > $product->stock) {
            return $this->error(
                $product->stock > 0
                    ? "Only {$product->stock} left in stock"
                    : 'This product is out of stock',
                422
            );
        }

        if ($item) {
            $item->update(['quantity' => $newQty, 'price' => $product->price]);
        } else {
            $cart->items()->create([
                'product_id' => $product->id,
                'quantity' => $newQty,
                'price' => $product->price, // price when it was added
            ]);
        }

        return $this->cartResponse($cart, 'Added to cart', 201);
    }

    // PUT /api/cart/items/{item}   { quantity }
    public function updateItem(Request $request, CartItem $item): JsonResponse
    {
        $this->ensureOwner($request, $item);

        $data = $request->validate([
            'quantity' => 'required|integer|min:1|max:99',
        ]);

        $product = $item->product;
        abort_if(! $product, 404, 'Product no longer exists');

        if ($data['quantity'] > $product->stock) {
            return $this->error(
                $product->stock > 0
                    ? "Only {$product->stock} left in stock"
                    : 'This product is out of stock',
                422
            );
        }

        $item->update([
            'quantity' => $data['quantity'],
            'price' => $product->price,
        ]);

        return $this->cartResponse($item->cart, 'Cart updated');
    }

    // DELETE /api/cart/items/{item}
    public function destroyItem(Request $request, CartItem $item): JsonResponse
    {
        $this->ensureOwner($request, $item);

        $cart = $item->cart;
        $item->delete();

        return $this->cartResponse($cart, 'Item removed');
    }

    // DELETE /api/cart
    public function clear(Request $request): JsonResponse
    {
        $cart = $this->activeCart($request);
        $cart->items()->delete();

        return $this->cartResponse($cart, 'Cart cleared');
    }

    // ───────────── helpers ─────────────

    private function activeCart(Request $request): Cart
    {
        return Cart::firstOrCreate([
            'user_id' => $request->user()->id,
            'status' => 'active',
        ]);
    }

    // A user may only touch items inside their own cart.
    private function ensureOwner(Request $request, CartItem $item): void
    {
        abort_if(
            $item->cart->user_id !== $request->user()->id,
            403,
            'Forbidden'
        );
    }

    private function error(string $message, int $status): JsonResponse
    {
        return response()->json(['status' => false, 'message' => $message], $status);
    }

    // One consistent shape for every cart endpoint. Totals are calculated
    // here on the server from the product's real price — never trust the app.
    private function cartResponse(Cart $cart, string $message = 'OK', int $status = 200): JsonResponse
    {
        $cart->load('items.product.store');

        $items = $cart->items
            ->filter(fn ($item) => $item->product !== null)
            ->map(fn ($item) => [
                'id' => $item->id,
                'quantity' => $item->quantity,
                'price' => (float) $item->product->price,
                'line_total' => round($item->quantity * (float) $item->product->price, 2),
                'product' => [
                    'id' => $item->product->id,
                    'name' => $item->product->name,
                    'image' => $item->product->image,
                    'stock' => $item->product->stock,
                    'store_name' => $item->product->store?->name ?? 'Ecomace',
                ],
            ])
            ->values();

        return response()->json([
            'status' => true,
            'message' => $message,
            'cart' => [
                'id' => $cart->id,
                'items' => $items,
                'items_count' => $items->sum('quantity'),
                'total' => round($items->sum('line_total'), 2),
            ],
        ], $status);
    }
}

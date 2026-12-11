<?php

namespace App\Http\Controllers;

use App\Models\Adress;
use App\Models\Cart;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    // GET /api/orders
    public function index(Request $request): JsonResponse
    {
        $orders = Order::with(['items', 'address'])
            ->where('user_id', $request->user()->id)
            ->latest()
            ->get();

        return response()->json([
            'status' => true,
            'orders' => $orders->map(fn ($o) => $this->format($o))->values(),
        ]);
    }

    // GET /api/orders/{order}
    public function show(Request $request, Order $order): JsonResponse
    {
        abort_if($order->user_id !== $request->user()->id, 403, 'Forbidden');

        $order->load(['items', 'address']);

        return response()->json([
            'status' => true,
            'order'  => $this->format($order),
        ]);
    }

    // POST /api/orders   { address_id, payment_method?, note? }
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'address_id'     => 'required|integer|exists:adresses,id',
            'payment_method' => 'sometimes|string|in:cod', // add 'aba' later
            'note'           => 'nullable|string|max:500',
        ]);

        // The address must belong to THIS user.
        $address = Adress::where('id', $data['address_id'])
            ->where('user_id', $user->id)
            ->first();

        if (! $address) {
            return $this->error('Please choose a valid delivery address', 422);
        }

        try {
            $order = DB::transaction(function () use ($user, $address, $data) {
                $cart = Cart::where('user_id', $user->id)
                    ->where('status', 'active')
                    ->first();

                $cartItems = $cart ? $cart->items()->get() : collect();

                if ($cartItems->isEmpty()) {
                    throw new \DomainException('Your cart is empty');
                }

                // Re-check everything at the moment of checkout: stock and
                // price can change after an item was put in the cart.
                $total = 0;
                $lines = [];

                foreach ($cartItems as $item) {
                    $product = Product::lockForUpdate()->find($item->product_id);

                    if (! $product || ! $product->is_available) {
                        throw new \DomainException(
                            ($product?->name ?? 'A product') . ' is no longer available'
                        );
                    }

                    if ($item->quantity > $product->stock) {
                        throw new \DomainException(
                            $product->stock > 0
                                ? "Only {$product->stock} left of {$product->name}"
                                : "{$product->name} is out of stock"
                        );
                    }

                    $total += $product->price * $item->quantity;
                    $lines[] = [$product, $item->quantity];
                }

                $order = Order::create([
                    'user_id'        => $user->id,
                    'address_id'     => $address->id,
                    'status'         => 'pending',
                    'total_amount'   => round($total, 2),
                    'payment_method' => $data['payment_method'] ?? 'cod',
                    'note'           => $data['note'] ?? null,
                ]);

                foreach ($lines as [$product, $qty]) {
                    $order->items()->create([
                        'product_id'   => $product->id,
                        'product_name' => $product->name,   // snapshot
                        'quantity'     => $qty,
                        'price'        => $product->price,  // snapshot
                    ]);

                    $product->decrement('stock', $qty);
                }

                // This cart is finished; the next add-to-cart starts a new one.
                $cart->update(['status' => 'checked_out']);

                return $order;
            });
        } catch (\DomainException $e) {
            // Any exception rolls the whole transaction back automatically.
            return $this->error($e->getMessage(), 422);
        }

        $order->load(['items', 'address']);

        return response()->json([
            'status'  => true,
            'message' => 'Order placed successfully',
            'order'   => $this->format($order),
        ], 201);
    }

    // ───────────── helpers ─────────────

    private function error(string $message, int $status): JsonResponse
    {
        return response()->json(['status' => false, 'message' => $message], $status);
    }

    private function format(Order $order): array
    {
        return [
            'id'             => $order->id,
            'status'         => $order->status,
            'total_amount'   => (float) $order->total_amount,
            'payment_method' => $order->payment_method,
            'note'           => $order->note,
            'created_at'     => $order->created_at?->toIso8601String(),
            'address'        => $order->address ? [
                'id'     => $order->address->id,
                'street' => $order->address->street,
                'city'   => $order->address->city,
            ] : null,
            'items'          => $order->items->map(fn ($i) => [
                'product_id'   => $i->product_id,
                'product_name' => $i->product_name,
                'quantity'     => $i->quantity,
                'price'        => (float) $i->price,
                'line_total'   => round($i->quantity * (float) $i->price, 2),
            ])->values(),
        ];
    }
}

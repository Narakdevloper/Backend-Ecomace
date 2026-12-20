<?php

namespace App\Http\Controllers;

use App\Models\Adress;
use App\Models\Cart;
use App\Models\Order;
use App\Models\Product;
use App\Services\Payments\PaymentService;
use App\Services\PaywayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OrderController extends Controller
{
    // GET /api/orders
    public function index(Request $request): JsonResponse
    {
        $orders = Order::with(['items', 'address', 'sellerOrders'])
            ->where('user_id', $request->user()->id)
            ->latest()
            ->get();

        return response()->json([
            'status' => true,
            'orders' => $orders->map(fn ($o) => $this->format($o))->values(),
        ]);
    }

    // GET /api/orders/{order}
    public function show(Request $request, Order $order, PaywayService $payway): JsonResponse
    {
        abort_if($order->user_id !== $request->user()->id, 403, 'Forbidden');

        if ($order->payment_method === 'payway'
            && $order->payment_status !== 'paid'
            && Cache::add('payway-status-check:order:'.$order->id, true, 10)) {
            $payway->syncPaymentIfPaid($order);
            $order->refresh();
        }

        $order->load(['items', 'address', 'sellerOrders']);

        return response()->json([
            'status' => true,
            'order' => $this->format($order),
        ]);
    }

    // POST /api/orders   { address_id, payment_method?, note? }
    public function store(Request $request, PaymentService $payments): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'address_id' => 'required|integer|exists:adresses,id',
            'delivery_phone' => 'required|string|min:6|max:30',
            'payment_method' => 'sometimes|string|in:cod,mock,payway',
            'note' => 'nullable|string|max:500',
        ]);

        // Do not consume the cart or reserve stock for a PayWay order until
        // credentials for the selected PayWay environment are configured.
        if (($data['payment_method'] ?? 'cod') === 'payway' && (! filled(config('services.payway.merchant_id')) || ! filled(config('services.payway.api_key')))) {
            return $this->error('PayWay is not set up yet. Add the Merchant ID and API Key for the selected environment first.', 422);
        }

        // The address must belong to THIS user.
        $address = Adress::where('id', $data['address_id'])
            ->where('user_id', $user->id)
            ->first();

        if (! $address) {
            return $this->error('Please choose a valid delivery address', 422);
        }

        try {
            $order = DB::transaction(function () use ($user, $address, $data, $payments) {
                $cart = Cart::where('user_id', $user->id)
                    ->where('status', 'active')
                    ->lockForUpdate()
                    ->first();

                $cartItems = $cart ? $cart->items()->with('product.store')->get() : collect();

                if ($cartItems->isEmpty()) {
                    throw new \DomainException('Your cart is empty');
                }

                // Re-check everything at the moment of checkout: stock and
                // price can change after an item was put in the cart.
                $total = 0;
                $lines = [];

                foreach ($cartItems as $item) {
                    $product = Product::query()->lockForUpdate()->with('store')->find($item->product_id);

                    if (! $product || ! $product->is_available) {
                        throw new \DomainException(
                            ($product?->name ?? 'A product').' is no longer available'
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

                $method = $data['payment_method'] ?? 'cod';
                $order = Order::create([
                    'user_id' => $user->id,
                    'address_id' => $address->id,
                    'delivery_phone' => trim($data['delivery_phone']),
                    'status' => 'pending',
                    'total_amount' => round($total, 2),
                    'payment_method' => $method,
                    'payment_status' => 'pending',
                    'payment_provider' => in_array($method, ['mock', 'payway'], true) ? $method : null,
                    'currency' => 'USD',
                    'note' => $data['note'] ?? null,
                ]);
                $order->statusHistory()->create([
                    'changed_by_user_id' => $user->id,
                    'from_status' => null,
                    'to_status' => 'pending',
                    'reason' => 'Order placed by customer',
                ]);

                $groups = collect($lines)->groupBy(fn ($line) => $line[0]->store_id ?? 'platform');
                $orderCommission = 0;
                foreach ($groups as $group) {
                    [$firstProduct] = $group->first();
                    $storeId = $firstProduct->store_id;
                    $storeName = $firstProduct->store?->name ?? 'Ecomace';
                    $commissionRate = $firstProduct->store ? (float) $firstProduct->store->commission_rate : 0;
                    $subtotal = round($group->sum(fn ($line) => (float) $line[0]->price * $line[1]), 2);
                    $commissionAmount = round($group->sum(fn ($line) => round((float) $line[0]->price * $line[1] * $commissionRate / 100, 2)), 2);
                    $sellerOrder = $order->sellerOrders()->create([
                        'store_id' => $storeId,
                        'store_name' => $storeName,
                        'order_number' => 'SO-'.$order->id.'-'.($storeId ?: 'platform'),
                        'status' => 'pending',
                        'payment_status' => 'pending',
                        'currency' => $order->currency,
                        'subtotal' => $subtotal,
                        'commission_rate' => $commissionRate,
                        'commission_amount' => $commissionAmount,
                        'seller_earnings' => max(0, round($subtotal - $commissionAmount, 2)),
                    ]);
                    $orderCommission += $commissionAmount;
                    foreach ($group as [$product, $qty]) {
                        $lineCommission = round((float) $product->price * $qty * $commissionRate / 100, 2);
                        $order->items()->create([
                            'seller_order_id' => $sellerOrder->id,
                            'product_id' => $product->id,
                            'store_id' => $storeId,
                            'store_name' => $storeName,
                            'product_name' => $product->name,   // snapshot
                            'quantity' => $qty,
                            'price' => $product->price,  // snapshot
                            'seller_status' => 'pending',
                            'commission_rate' => $commissionRate,
                            'commission_amount' => $lineCommission,
                        ]);

                        $product->decrement('stock', $qty);
                    }
                }

                $order->update(['commission_amount' => round($orderCommission, 2)]);
                if ($method === 'mock') {
                    $payments->chargeMock($order->refresh());
                }

                // This cart is finished; the next add-to-cart starts a new one.
                $cart->update(['status' => 'checked_out']);

                return $order;
            });
        } catch (\DomainException $e) {
            // Any exception rolls the whole transaction back automatically.
            return $this->error($e->getMessage(), 422);
        }

        $order->load(['items', 'address', 'sellerOrders']);

        return response()->json([
            'status' => true,
            'message' => 'Order placed successfully',
            'order' => $this->format($order),
        ], 201);
    }

    public function payWayQr(Request $request, Order $order, PaywayService $payway): JsonResponse
    {
        abort_if($order->user_id !== $request->user()->id, 403, 'Forbidden');
        abort_if($order->payment_method !== 'payway', 422, 'This order does not use PayWay.');

        return response()->json([
            'status' => true,
            'payment' => $payway->createPaymentLink($order->load(['items', 'user'])),
        ]);
    }

    // POST /api/orders/{order}/pay-khqr  -> ABA KHQR generated by PayWay (no PayWay chooser page)
    public function payWayKhqr(Request $request, Order $order, PaywayService $payway): JsonResponse
    {
        abort_if($order->user_id !== $request->user()->id, 403, 'Forbidden');
        abort_if($order->payment_method !== 'payway', 422, 'This order does not use PayWay.');

        return response()->json([
            'status' => true,
            'payment' => $payway->generateQr($order->load(['items', 'user'])),
        ]);
    }

    public function paywayCallback(Request $request, PaywayService $payway): JsonResponse
    {
        $payload = $request->json()->all() ?: $request->all();
        Log::info('PayWay callback endpoint reached.', [
            'tran_id' => $payload['tran_id'] ?? null,
            'merchant_ref_no' => $payload['merchant_ref_no'] ?? null,
            'status' => $payload['status'] ?? null,
        ]);
        $payway->handleCallback($payload);

        return response()->json(['status' => 'received'], 200);
    }

    // ───────────── helpers ─────────────

    private function error(string $message, int $status): JsonResponse
    {
        return response()->json(['status' => false, 'message' => $message], $status);
    }

    private function format(Order $order): array
    {
        return [
            'id' => $order->id,
            'status' => $order->status,
            'total_amount' => (float) $order->total_amount,
            'payment_method' => $order->payment_method,
            'payment_status' => $order->payment_status,
            'delivery_phone' => $order->delivery_phone,
            'currency' => $order->currency,
            'commission_amount' => (float) $order->commission_amount,
            'note' => $order->note,
            'created_at' => $order->created_at?->toIso8601String(),
            'address' => $order->address ? [
                'id' => $order->address->id,
                'street' => $order->address->street,
                'city' => $order->address->city,
            ] : null,
            'items' => $order->items->map(fn ($i) => [
                'product_id' => $i->product_id,
                'product_name' => $i->product_name,
                'quantity' => $i->quantity,
                'price' => (float) $i->price,
                'line_total' => round($i->quantity * (float) $i->price, 2),
                'seller_status' => $i->seller_status,
                'store_id' => $i->store_id,
                'store_name' => $i->store_name,
            ])->values(),
            'seller_orders' => $order->sellerOrders->map(fn ($sellerOrder) => [
                'id' => $sellerOrder->id,
                'order_number' => $sellerOrder->order_number,
                'store_id' => $sellerOrder->store_id,
                'store_name' => $sellerOrder->store_name,
                'status' => $sellerOrder->status,
                'payment_status' => $sellerOrder->payment_status,
                'subtotal' => (float) $sellerOrder->subtotal,
                'commission_amount' => (float) $sellerOrder->commission_amount,
                'seller_earnings' => (float) $sellerOrder->seller_earnings,
            ])->values(),
        ];
    }
}

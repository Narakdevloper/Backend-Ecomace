<?php

namespace App\Services;

use App\Models\CodCollection;
use App\Models\Order;
use App\Models\Product;
use App\Models\SellerOrder;
use App\Models\User;
use App\Services\Finance\SellerFinanceService;
use App\Services\Payments\PaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderStatusService
{
    public function __construct(
        private readonly SellerFinanceService $finance,
        private readonly PaymentService $payments,
    ) {}

    public function transition(Order $order, string $target, User $actor, ?string $reason = null): Order
    {
        return DB::transaction(function () use ($order, $target, $actor, $reason): Order {
            $locked = Order::query()->lockForUpdate()->with('sellerOrders.items')->findOrFail($order->id);
            if (! $locked->canTransitionTo($target)) {
                throw ValidationException::withMessages([
                    'status' => "Order cannot move from {$locked->status} to {$target}.",
                ]);
            }

            foreach ($locked->sellerOrders as $sellerOrder) {
                if (! $sellerOrder->canTransitionTo($target)) {
                    throw ValidationException::withMessages([
                        'status' => "Seller order {$sellerOrder->order_number} cannot move from {$sellerOrder->status} to {$target}.",
                    ]);
                }
                $this->applySellerOrderStatus($sellerOrder, $target, $actor, $reason);
            }

            $previous = $locked->status;
            $locked->update([
                'status' => $target,
                'cancelled_at' => $target === 'cancelled' ? now() : $locked->cancelled_at,
                'cancellation_reason' => $target === 'cancelled' ? $reason : $locked->cancellation_reason,
            ]);
            $locked->statusHistory()->create([
                'changed_by_user_id' => $actor->id,
                'from_status' => $previous,
                'to_status' => $target,
                'reason' => $reason,
            ]);

            return $locked->load(['user:id,name,email,phone', 'address', 'items.product', 'sellerOrders.items']);
        });
    }

    public function transitionSellerOrder(SellerOrder $sellerOrder, string $target, User $actor, ?string $reason = null): SellerOrder
    {
        return DB::transaction(function () use ($sellerOrder, $target, $actor, $reason): SellerOrder {
            $locked = SellerOrder::query()->lockForUpdate()->with('items')->findOrFail($sellerOrder->id);
            if (! $locked->canTransitionTo($target)) {
                throw ValidationException::withMessages([
                    'status' => "Seller order cannot move from {$locked->status} to {$target}.",
                ]);
            }

            $this->applySellerOrderStatus($locked, $target, $actor, $reason);
            $parent = Order::query()->lockForUpdate()->findOrFail($locked->order_id);
            $this->syncParentStatus($parent, $actor, $reason);

            return $locked->refresh()->load(['items', 'store', 'order']);
        });
    }

    private function applySellerOrderStatus(SellerOrder $sellerOrder, string $target, User $actor, ?string $reason): void
    {
        $previous = $sellerOrder->status;
        if ($target === 'cancelled' && $sellerOrder->payment_status === 'paid') {
            $this->payments->refundSellerOrder($sellerOrder, $actor, $reason ?: 'Seller order cancelled');
        }
        if ($target === 'cancelled') {
            foreach ($sellerOrder->items as $item) {
                if ($item->product_id === null) {
                    continue;
                }
                $product = Product::query()->lockForUpdate()->find($item->product_id);
                if ($product) {
                    $previousStock = $product->stock;
                    $product->increment('stock', $item->quantity);
                    $product->inventoryAdjustments()->create([
                        'changed_by_user_id' => $actor->id,
                        'previous_stock' => $previousStock,
                        'new_stock' => $previousStock + $item->quantity,
                        'change_amount' => $item->quantity,
                        'reason' => "Restocked from cancelled seller order {$sellerOrder->order_number}",
                    ]);
                }
            }
        }

        $sellerOrder->update([
            'status' => $target,
            'delivered_at' => $target === 'delivered' ? now() : $sellerOrder->delivered_at,
        ]);
        $sellerOrder->items()->update(['seller_status' => $target]);
        $sellerOrder->statusHistory()->create([
            'changed_by_user_id' => $actor->id,
            'from_status' => $previous,
            'to_status' => $target,
            'reason' => $reason,
        ]);

        if ($target === 'delivered') {
            $order = Order::query()->findOrFail($sellerOrder->order_id);
            if ($order->payment_method === 'cod') {
                CodCollection::firstOrCreate(
                    ['seller_order_id' => $sellerOrder->id],
                    ['expected_amount' => $sellerOrder->subtotal, 'status' => 'pending'],
                );
            } elseif ($sellerOrder->payment_status === 'paid') {
                $this->finance->postSellerEarnings($sellerOrder->refresh());
            }
        }
    }

    private function syncParentStatus(Order $order, User $actor, ?string $reason): void
    {
        $children = $order->sellerOrders()->pluck('status');
        if ($children->isEmpty()) {
            return;
        }
        $next = match (true) {
            $children->every(fn (string $status) => $status === 'cancelled') => 'cancelled',
            $children->every(fn (string $status) => in_array($status, ['delivered', 'cancelled'], true)) => 'delivered',
            $children->contains('processing') => 'processing',
            $children->contains('shipped') => 'shipped',
            $children->contains('confirmed') => 'confirmed',
            default => 'pending',
        };
        if ($order->status === $next) {
            return;
        }

        $previous = $order->status;
        $order->update([
            'status' => $next,
            'cancelled_at' => $next === 'cancelled' ? now() : $order->cancelled_at,
            'cancellation_reason' => $next === 'cancelled' ? $reason : $order->cancellation_reason,
        ]);
        $order->statusHistory()->create([
            'changed_by_user_id' => $actor->id,
            'from_status' => $previous,
            'to_status' => $next,
            'reason' => $reason ?: 'Status synchronized from seller sub-orders',
        ]);
    }
}

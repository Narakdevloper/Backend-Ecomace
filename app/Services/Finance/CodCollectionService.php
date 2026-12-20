<?php

namespace App\Services\Finance;

use App\Models\CodCollection;
use App\Models\FinancialTransaction;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\SellerOrder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CodCollectionService
{
    public function __construct(private readonly SellerFinanceService $finance) {}

    public function reconcile(SellerOrder $sellerOrder, float $collectedAmount, User $admin, ?string $note): CodCollection
    {
        return DB::transaction(function () use ($sellerOrder, $collectedAmount, $admin, $note): CodCollection {
            $locked = SellerOrder::query()->lockForUpdate()->with('order')->findOrFail($sellerOrder->id);
            if ($locked->order->payment_method !== 'cod') {
                throw ValidationException::withMessages(['seller_order' => 'Only COD seller orders can be reconciled here.']);
            }
            if ($locked->status !== 'delivered') {
                throw ValidationException::withMessages(['seller_order' => 'A COD collection can be reconciled after delivery.']);
            }

            $collection = CodCollection::firstOrNew(['seller_order_id' => $locked->id]);
            $expected = round((float) $locked->subtotal, 2);
            $collectedAmount = round($collectedAmount, 2);
            if ($collection->exists && $collection->status === 'collected'
                && abs((float) $collection->collected_amount - $collectedAmount) >= 0.01) {
                throw ValidationException::withMessages([
                    'collected_amount' => 'A completed COD collection cannot be changed. Contact an administrator to record a correction.',
                ]);
            }
            $status = abs($expected - $collectedAmount) < 0.01
                ? 'collected'
                : ($collectedAmount < $expected ? 'short' : 'overpaid');
            $collection->fill([
                'recorded_by' => $admin->id,
                'expected_amount' => $expected,
                'collected_amount' => $collectedAmount,
                'status' => $status,
                'note' => $note,
                'reconciled_at' => now(),
            ])->save();

            if ($status === 'collected') {
                $locked->update(['payment_status' => 'paid']);
                PaymentTransaction::firstOrCreate(
                    ['provider_reference' => 'COD-COLLECT-'.$locked->id],
                    [
                        'order_id' => $locked->order_id,
                        'kind' => 'payment',
                        'provider' => 'cod',
                        'amount' => $collectedAmount,
                        'currency' => $locked->currency,
                        'status' => 'paid',
                        'request_data' => ['seller_order_id' => $locked->id],
                        'response_data' => ['reconciled_by_admin' => $admin->id],
                        'paid_at' => now(),
                    ],
                );
                FinancialTransaction::firstOrCreate(
                    ['reference' => 'cod-collected:'.$locked->id],
                    [
                        'store_id' => $locked->store_id,
                        'order_id' => $locked->order_id,
                        'seller_order_id' => $locked->id,
                        'recorded_by' => $admin->id,
                        'account' => 'platform',
                        'kind' => 'cod_collection',
                        'direction' => 'credit',
                        'status' => 'posted',
                        'amount' => $collectedAmount,
                        'currency' => $locked->currency,
                        'description' => 'COD reconciled for '.$locked->order_number,
                    ],
                );
                $this->finance->postSellerEarnings($locked->refresh());
            } else {
                $locked->update(['payment_status' => 'partially_paid']);
            }

            $parent = Order::query()->lockForUpdate()->findOrFail($locked->order_id);
            $statuses = $parent->sellerOrders()->pluck('payment_status');
            $paymentStatus = match (true) {
                $statuses->isNotEmpty() && $statuses->every(fn (string $status) => $status === 'refunded') => 'refunded',
                $statuses->contains('refunded') => 'partially_refunded',
                $statuses->every(fn (string $status) => $status === 'paid') => 'paid',
                $statuses->contains('partially_paid') => 'partially_paid',
                default => 'pending',
            };
            $parent->update([
                'payment_status' => $paymentStatus,
                'paid_at' => $paymentStatus === 'paid' ? ($parent->paid_at ?: now()) : null,
            ]);

            return $collection->refresh();
        });
    }
}

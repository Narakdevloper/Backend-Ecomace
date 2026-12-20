<?php

namespace App\Services\Payments;

use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\SellerOrder;
use App\Models\User;
use App\Services\Finance\SellerFinanceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly PayWayPaymentService $payway,
        private readonly SellerFinanceService $finance,
    ) {}

    public function chargeMock(Order $order): PaymentTransaction
    {
        if (! app()->environment(['local', 'testing'])) {
            throw ValidationException::withMessages(['payment_method' => 'Mock payments are available only in development.']);
        }

        return DB::transaction(function () use ($order): PaymentTransaction {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($lockedOrder->payment_status === 'paid') {
                return $lockedOrder->paymentTransactions()->where('kind', 'payment')->where('status', 'paid')->latest()->firstOrFail();
            }

            $result = $this->gateway->charge($lockedOrder);
            $payment = $lockedOrder->paymentTransactions()->create([
                'kind' => 'payment',
                'provider' => 'mock',
                'provider_reference' => $result->reference,
                'amount' => $lockedOrder->total_amount,
                'currency' => $lockedOrder->currency ?: 'USD',
                'status' => $result->status,
                'request_data' => $result->requestData,
                'response_data' => $result->responseData,
                'paid_at' => $result->status === 'paid' ? now() : null,
            ]);
            $lockedOrder->update([
                'payment_status' => $result->status,
                'payment_provider' => 'mock',
                'payment_reference' => $result->reference,
                'paid_at' => $result->status === 'paid' ? now() : null,
            ]);
            if ($result->status === 'paid') {
                foreach ($lockedOrder->sellerOrders as $sellerOrder) {
                    $sellerOrder->update(['payment_status' => 'paid']);
                    if ($sellerOrder->status === 'delivered') {
                        $this->finance->postSellerEarnings($sellerOrder->refresh());
                    }
                }
            }

            return $payment;
        });
    }

    public function refund(Order $order, User $admin, ?string $reason = null): PaymentTransaction
    {
        return DB::transaction(function () use ($order, $admin, $reason): PaymentTransaction {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            if (! in_array($lockedOrder->payment_status, ['paid', 'partially_refunded'], true)) {
                throw ValidationException::withMessages(['order' => 'Only paid or partially refunded orders can be refunded.']);
            }
            $refund = null;
            foreach ($lockedOrder->sellerOrders()->lockForUpdate()->get() as $sellerOrder) {
                if ($sellerOrder->payment_status === 'paid') {
                    $refund = $this->refundSellerOrderLocked($lockedOrder, $sellerOrder, $admin, $reason);
                }
            }
            $this->syncPaymentStatus($lockedOrder);

            if ($refund === null) {
                throw ValidationException::withMessages(['order' => 'No paid seller orders were found to refund.']);
            }

            return $refund;
        });
    }

    public function refundSellerOrder(SellerOrder $sellerOrder, User $actor, ?string $reason = null): PaymentTransaction
    {
        return DB::transaction(function () use ($sellerOrder, $actor, $reason): PaymentTransaction {
            $lockedSellerOrder = SellerOrder::query()->lockForUpdate()->findOrFail($sellerOrder->id);
            $order = Order::query()->lockForUpdate()->findOrFail($lockedSellerOrder->order_id);
            if ($lockedSellerOrder->payment_status !== 'paid') {
                throw ValidationException::withMessages(['seller_order' => 'Only a paid seller order can be refunded.']);
            }

            $refund = $this->refundSellerOrderLocked($order, $lockedSellerOrder, $actor, $reason);
            $this->syncPaymentStatus($order);

            return $refund;
        });
    }

    private function refundSellerOrderLocked(Order $order, SellerOrder $sellerOrder, User $actor, ?string $reason): PaymentTransaction
    {
        if ($sellerOrder->payment_status === 'refunded') {
            throw ValidationException::withMessages(['seller_order' => 'This seller order has already been refunded.']);
        }
        $originalQuery = $order->paymentTransactions()->where('kind', 'payment')->where('status', 'paid');
        if ($order->payment_method === 'cod') {
            $originalQuery->where('provider_reference', 'COD-COLLECT-'.$sellerOrder->id);
        }
        $original = $originalQuery->latest()->firstOrFail();
        $amount = (float) $sellerOrder->subtotal;
        $result = $original->provider === 'payway'
            ? $this->payway->refund($order, $amount, $original->provider_reference)
            : ($original->provider === 'cod'
                ? new PaymentResult(
                    status: 'refunded',
                    reference: 'COD-REFUND-'.$sellerOrder->id.'-'.Str::upper(Str::random(6)),
                    requestData: ['manual_cash_refund' => true, 'amount' => $amount],
                    responseData: ['recorded_by_admin' => $actor->id],
                )
                : $this->gateway->refund($order, $amount, $original->provider_reference));
        $refund = $order->paymentTransactions()->create([
            'original_transaction_id' => $original->id,
            'kind' => 'refund',
            'provider' => $original->provider,
            'provider_reference' => $result->reference,
            'amount' => $amount,
            'currency' => $order->currency ?: 'USD',
            'status' => $result->status,
            'request_data' => $result->requestData + ['seller_order_id' => $sellerOrder->id, 'reason' => $reason],
            'response_data' => $result->responseData,
            'paid_at' => $result->status === 'refunded' ? now() : null,
        ]);
        if ($result->status === 'refunded') {
            $sellerOrder->update(['payment_status' => 'refunded']);
            $this->finance->reverseSellerEarnings($sellerOrder->refresh(), $actor, $reason);
        }

        return $refund;
    }

    private function syncPaymentStatus(Order $order): void
    {
        $statuses = $order->sellerOrders()->pluck('payment_status');
        $next = match (true) {
            $statuses->isNotEmpty() && $statuses->every(fn (string $status) => $status === 'refunded') => 'refunded',
            $statuses->contains('refunded') => 'partially_refunded',
            $statuses->every(fn (string $status) => $status === 'paid') => 'paid',
            $statuses->contains('partially_paid') => 'partially_paid',
            default => 'pending',
        };
        $order->update(['payment_status' => $next, 'paid_at' => $next === 'paid' ? $order->paid_at : null]);
    }
}

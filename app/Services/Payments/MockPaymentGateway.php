<?php

namespace App\Services\Payments;

use App\Models\Order;
use Illuminate\Support\Str;

class MockPaymentGateway implements PaymentGatewayInterface
{
    public function charge(Order $order): PaymentResult
    {
        $reference = 'MOCK-PAY-'.$order->id.'-'.Str::upper(Str::random(8));

        return new PaymentResult(
            status: 'paid',
            reference: $reference,
            requestData: ['mode' => 'development_mock', 'order_id' => $order->id],
            responseData: ['approved' => true, 'message' => 'Simulated payment approved'],
        );
    }

    public function refund(Order $order, float $amount, string $reference): PaymentResult
    {
        return new PaymentResult(
            status: 'refunded',
            reference: 'MOCK-REFUND-'.$order->id.'-'.Str::upper(Str::random(8)),
            requestData: ['original_reference' => $reference, 'amount' => $amount],
            responseData: ['approved' => true, 'message' => 'Simulated refund approved'],
        );
    }
}

<?php

namespace App\Services\Payments;

use App\Models\Order;

interface PaymentGatewayInterface
{
    public function charge(Order $order): PaymentResult;

    public function refund(Order $order, float $amount, string $reference): PaymentResult;
}

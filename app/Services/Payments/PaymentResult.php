<?php

namespace App\Services\Payments;

class PaymentResult
{
    public function __construct(
        public readonly string $status,
        public readonly string $reference,
        public readonly array $requestData = [],
        public readonly array $responseData = [],
    ) {}
}

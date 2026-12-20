<?php

namespace App\Services;

use App\Models\Order;
use App\Models\PaymentTransaction;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class PaywayService
{
    private const GENERATE_QR_HASH_FIELDS = [
        'req_time', 'merchant_id', 'tran_id', 'amount', 'items', 'first_name',
        'last_name', 'email', 'phone', 'purchase_type', 'payment_option',
        'callback_url', 'return_deeplink', 'currency', 'custom_fields',
        'return_params', 'payout', 'lifetime', 'qr_image_template',
    ];

    public function createPaymentLink(Order $order): array
    {
        $this->assertConfigured();
        abort_unless($order->payment_method === 'payway', 422, 'This order does not use PayWay.');
        abort_if($order->payment_status === 'paid', 422, 'This order is already paid.');

        $callbackUrl = (string) config('services.payway.callback_url');
        if ($callbackUrl === '' || ! str_starts_with($callbackUrl, 'https://')) {
            throw ValidationException::withMessages([
                'payment' => 'Set PAYWAY_CALLBACK_URL to a public HTTPS callback URL.',
            ]);
        }

        $lifetime = (int) config('services.payway.lifetime', 15);
        if ($lifetime < 3) {
            throw ValidationException::withMessages(['payment' => 'PAYWAY_LIFETIME must be at least 3 minutes.']);
        }

        $amount = $this->formatAmount((float) $order->total_amount, (string) $order->currency);
        $merchantId = (string) config('services.payway.merchant_id');
        $existingPayment = $order->paymentTransactions()
            ->where('provider', 'payway')
            ->where('kind', 'payment')
            ->where('status', 'pending')
            ->latest()
            ->first();
        if ($existingPayment && filled($existingPayment->response_data['payment_link'] ?? null)) {
            $expiresAt = (int) ($existingPayment->response_data['expires_at'] ?? 0);
            $existingCallbackUrl = (string) (
                $existingPayment->response_data['callback_url']
                ?? $existingPayment->request_data['callback_url']
                ?? ''
            );
            if ($expiresAt > time() && hash_equals($callbackUrl, $existingCallbackUrl)) {
                return [
                    'paymentLink' => $existingPayment->response_data['payment_link'],
                    'amount' => $amount,
                    'currency' => strtoupper((string) $order->currency),
                    'lifetime' => max(1, (int) ceil(($expiresAt - time()) / 60)),
                    'environment' => 'sandbox',
                ];
            }
            $existingPayment->update([
                'status' => $expiresAt > time() ? 'superseded' : 'expired',
            ]);
        }

        $tranId = $this->newTransactionId();
        $requestTime = gmdate('YmdHis');
        $name = trim((string) $order->user?->name);
        $expiresAt = time() + ($lifetime * 60);
        $merchantAuthData = json_encode([
            'mc_id' => $merchantId,
            'title' => 'Order #'.$order->id,
            'amount' => $amount,
            'currency' => strtoupper((string) $order->currency),
            'description' => $name === '' ? 'Ecomace order #'.$order->id : 'Order #'.$order->id.' for '.$name,
            'payment_limit' => '1',
            'expired_date' => (string) $expiresAt,
            'return_url' => base64_encode($callbackUrl),
            'merchant_ref_no' => $tranId,
        ], JSON_THROW_ON_ERROR);
        $merchantAuth = $this->encryptMerchantAuth($merchantAuthData);
        $hash = base64_encode(hash_hmac(
            'sha512',
            $requestTime.$merchantId.$merchantAuth,
            (string) config('services.payway.api_key'),
            true,
        ));
        $payment = DB::transaction(function () use ($order, $tranId, $amount, $callbackUrl): PaymentTransaction {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            abort_if($lockedOrder->payment_status === 'paid', 422, 'This order is already paid.');
            $lockedOrder->update([
                'tran_id' => $tranId,
                'status' => 'pending',
                'payment_status' => 'pending',
                'payment_provider' => 'payway',
            ]);

            return $lockedOrder->paymentTransactions()->create([
                'kind' => 'payment',
                'provider' => 'payway',
                'provider_reference' => $tranId,
                'amount' => $amount,
                'currency' => strtoupper((string) $lockedOrder->currency),
                'status' => 'pending',
                'request_data' => [
                    'order_id' => $lockedOrder->id,
                    'payment_mode' => 'link',
                    'payway_base_url' => (string) config('services.payway.base_url'),
                    'callback_url' => $callbackUrl,
                ],
            ]);
        });

        $response = Http::acceptJson()->timeout(30)->asMultipart()->post(
            $this->endpoint('api/merchant-portal/merchant-access/payment-link/create'),
            [
                'request_time' => $requestTime,
                'merchant_id' => $merchantId,
                'merchant_auth' => $merchantAuth,
                'hash' => $hash,
            ],
        );
        $data = $response->json() ?? [];
        $responseStatus = is_array($data['status'] ?? null) ? $data['status'] : [];

        if (! $response->successful() || (string) ($responseStatus['code'] ?? '') !== '00') {
            $payment->update(['status' => 'failed', 'response_data' => ['status' => $responseStatus]]);
            Log::warning('PayWay payment link creation failed.', [
                'status_code' => $responseStatus['code'] ?? null,
                'message' => $responseStatus['message'] ?? null,
                'validation_fields' => is_array($data['errors'] ?? null) ? array_keys($data['errors']) : [],
                'trace_id' => $responseStatus['trace_id'] ?? $data['trace_id'] ?? null,
            ]);
            throw ValidationException::withMessages([
                'payment' => (string) ($responseStatus['message'] ?? 'PayWay did not create the payment link.'),
            ]);
        }

        $paymentLink = $data['data']['payment_link'] ?? null;
        if (! is_string($paymentLink) || ! $this->isPayWayPaymentLink($paymentLink)) {
            $payment->update(['status' => 'failed', 'response_data' => ['status' => $responseStatus]]);
            throw ValidationException::withMessages(['payment' => 'PayWay returned an invalid payment link.']);
        }

        $payment->update(['response_data' => [
            'payment_link' => $paymentLink,
            'payway_link_id' => $data['data']['id'] ?? null,
            'callback_url' => $callbackUrl,
            'expires_at' => $expiresAt,
        ]]);

        return [
            'paymentLink' => $paymentLink,
            'amount' => $amount,
            'currency' => strtoupper((string) $order->currency),
            'lifetime' => $lifetime,
            'environment' => 'sandbox',
        ];
    }

    public function generateQr(Order $order): array
    {
        $this->assertConfigured();
        abort_unless($order->payment_method === 'payway', 422, 'This order does not use PayWay.');
        abort_if($order->payment_status === 'paid', 422, 'This order is already paid.');

        $amount = $this->formatAmount((float) $order->total_amount, (string) $order->currency);
        $callbackUrl = (string) config('services.payway.callback_url');
        if ($callbackUrl === '') {
            throw ValidationException::withMessages([
                'payment' => 'Set PAYWAY_CALLBACK_URL to a public HTTPS callback URL.',
            ]);
        }

        $tranId = $this->newTransactionId();
        $lifetime = (int) config('services.payway.lifetime', 15);
        if ($lifetime < 3) {
            throw ValidationException::withMessages(['payment' => 'PAYWAY_LIFETIME must be at least 3 minutes.']);
        }

        $existingQr = $order->paymentTransactions()
            ->where('provider', 'payway')
            ->where('kind', 'payment')
            ->where('status', 'pending')
            ->latest()
            ->first();
        if ($existingQr
            && ($existingQr->request_data['payment_mode'] ?? null) === 'qr'
            && $existingQr->provider_reference === $order->tran_id
            && hash_equals($callbackUrl, (string) ($existingQr->request_data['callback_url'] ?? ''))
            && (int) ($existingQr->response_data['expires_at'] ?? 0) > time()
            && filled($existingQr->response_data['qr_image'] ?? null)
            && filled($existingQr->response_data['qr_string'] ?? null)) {
            $expiresAt = (int) $existingQr->response_data['expires_at'];

            return [
                'tran_id' => $existingQr->provider_reference,
                'qrString' => $existingQr->response_data['qr_string'],
                'qrImage' => $existingQr->response_data['qr_image'],
                'abapay_deeplink' => $existingQr->response_data['abapay_deeplink'] ?? '',
                'app_store' => $existingQr->response_data['app_store'] ?? '',
                'play_store' => $existingQr->response_data['play_store'] ?? '',
                'amount' => $amount,
                'currency' => strtoupper((string) $order->currency),
                'lifetime' => max(1, (int) ceil(($expiresAt - time()) / 60)),
                'environment' => 'sandbox',
            ];
        }

        $items = base64_encode(json_encode($order->items->map(fn ($item) => [
            'name' => $item->product_name,
            'quantity' => (int) $item->quantity,
            'price' => $this->formatAmount((float) $item->price, (string) $order->currency),
        ])->values()->all(), JSON_THROW_ON_ERROR));
        $name = preg_split('/\s+/', trim((string) $order->user?->name), 2) ?: [];
        $optional = [
            'items' => $items,
            'first_name' => $name[0] ?? '',
            'last_name' => $name[1] ?? '',
            'email' => (string) ($order->user?->email ?? ''),
            'phone' => (string) ($order->delivery_phone ?? ''),
            'callback_url' => base64_encode($callbackUrl),
            'return_deeplink' => '',
            'custom_fields' => '',
            'return_params' => json_encode(['order_id' => $order->id], JSON_THROW_ON_ERROR),
            'payout' => '',
        ];

        $payload = [
            'req_time' => gmdate('YmdHis'),
            'merchant_id' => (string) config('services.payway.merchant_id'),
            'tran_id' => $tranId,
            'amount' => $amount,
            ...$optional,
            'purchase_type' => 'purchase',
            'payment_option' => 'abapay_khqr',
            'currency' => strtoupper((string) $order->currency),
            'lifetime' => $lifetime,
            'qr_image_template' => (string) config('services.payway.qr_image_template', 'template3_color'),
        ];
        $hashData = '';
        foreach (self::GENERATE_QR_HASH_FIELDS as $field) {
            $hashData .= (string) ($payload[$field] ?? '');
        }
        $payload['hash'] = base64_encode(hash_hmac(
            'sha512',
            $hashData,
            (string) config('services.payway.api_key'),
            true,
        ));

        $payment = DB::transaction(function () use ($order, $tranId, $amount, $callbackUrl): PaymentTransaction {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            $lockedOrder->update([
                'tran_id' => $tranId,
                'status' => 'pending',
                'payment_status' => 'pending',
                'payment_provider' => 'payway',
            ]);

            return $lockedOrder->paymentTransactions()->create([
                'kind' => 'payment',
                'provider' => 'payway',
                'provider_reference' => $tranId,
                'amount' => $amount,
                'currency' => strtoupper((string) $lockedOrder->currency),
                'status' => 'pending',
                'request_data' => [
                    'order_id' => $lockedOrder->id,
                    'payment_mode' => 'qr',
                    'payway_base_url' => (string) config('services.payway.base_url'),
                    'callback_url' => $callbackUrl,
                ],
            ]);
        });

        $response = $this->request()->post($this->endpoint('api/payment-gateway/v1/payments/generate-qr'), $payload);
        $data = $response->json() ?? [];
        $responseStatus = is_array($data['status'] ?? null) ? $data['status'] : [];
        Log::info('PayWay QR response.', [
            'status_code' => $responseStatus['code'] ?? null,
            'trace_id' => $responseStatus['trace_id'] ?? $data['trace_id'] ?? null,
        ]);

        if (! $response->successful() || (string) ($responseStatus['code'] ?? '') !== '0') {
            $message = (string) ($responseStatus['message'] ?? 'PayWay did not create the QR.');
            $payment->update(['status' => 'failed', 'response_data' => ['status' => $responseStatus]]);
            throw ValidationException::withMessages(['payment' => $message]);
        }

        foreach (['qrString', 'qrImage', 'abapay_deeplink', 'app_store', 'play_store'] as $field) {
            if (! is_string($data[$field] ?? null) || $data[$field] === '') {
                $payment->update(['status' => 'failed', 'response_data' => ['status' => $responseStatus]]);
                throw ValidationException::withMessages(['payment' => "PayWay response is missing {$field}."]);
            }
        }

        $payment->update(['response_data' => [
            'qr_string' => $data['qrString'],
            'qr_image' => $data['qrImage'],
            'abapay_deeplink' => $data['abapay_deeplink'],
            'app_store' => $data['app_store'],
            'play_store' => $data['play_store'],
            'expires_at' => time() + ($lifetime * 60),
        ]]);

        return [
            'tran_id' => $tranId,
            'qrString' => $data['qrString'],
            'qrImage' => $data['qrImage'],
            'abapay_deeplink' => $data['abapay_deeplink'],
            'app_store' => $data['app_store'],
            'play_store' => $data['play_store'],
            'amount' => $amount,
            'currency' => strtoupper((string) $order->currency),
            'lifetime' => $lifetime,
            'environment' => 'sandbox',
        ];
    }

    /**
     * Return PayWay's transaction data only after the Check Transaction API
     * confirms a successful response and an APPROVED payment.
     */
    public function verifiedTransaction(string $tranId): ?array
    {
        $this->assertConfigured();
        $reqTime = gmdate('YmdHis');
        $merchantId = (string) config('services.payway.merchant_id');
        $payload = [
            'req_time' => $reqTime,
            'merchant_id' => $merchantId,
            'tran_id' => $tranId,
            'hash' => base64_encode(hash_hmac(
                'sha512',
                $reqTime.$merchantId.$tranId,
                (string) config('services.payway.api_key'),
                true,
            )),
        ];

        $response = $this->request()->post($this->endpoint('api/payment-gateway/v1/payments/check-transaction-2'), $payload);
        $data = $response->json() ?? [];
        $status = is_array($data['status'] ?? null) ? $data['status'] : [];
        $transaction = is_array($data['data'] ?? null) ? $data['data'] : [];
        Log::info('PayWay transaction verification response.', [
            'tran_id' => $tranId,
            'http_status' => $response->status(),
            'status_code' => $status['code'] ?? null,
            'payment_status' => $transaction['payment_status'] ?? null,
            'trace_id' => $status['trace_id'] ?? $data['trace_id'] ?? null,
        ]);

        if (! $response->successful() || (string) ($status['code'] ?? '') !== '00') {
            return null;
        }

        return ($transaction['payment_status'] ?? null) === 'APPROVED' ? $transaction : null;
    }

    public function isPaid(string $tranId): bool
    {
        return $this->verifiedTransaction($tranId) !== null;
    }

    public function syncPaymentIfPaid(Order $order): bool
    {
        if ($order->payment_status === 'paid') {
            return true;
        }

        $attempts = $order->paymentTransactions()
            ->where('provider', 'payway')
            ->where('kind', 'payment')
            ->latest()
            ->get();
        $qrAttempt = $attempts->first(
            fn (PaymentTransaction $attempt): bool => ($attempt->request_data['payment_mode'] ?? null) === 'qr'
                && $attempt->provider_reference === $order->tran_id,
        );

        return $qrAttempt
            ? $this->syncQrTransactionIfPaid($order, $qrAttempt)
            : $this->syncPaymentLinkIfPaid($order);
    }

    private function syncQrTransactionIfPaid(Order $order, PaymentTransaction $attempt): bool
    {
        try {
            $tranId = (string) $order->tran_id;
            if ($tranId === '') {
                return false;
            }

            $transaction = $this->verifiedTransaction($tranId);
            if ($transaction === null) {
                return false;
            }

            $expectedAmount = (float) $this->formatAmount(
                (float) $order->total_amount,
                (string) $order->currency,
            );
            $paidAmount = $transaction['original_amount'] ?? $transaction['total_amount'] ?? null;
            $paidCurrency = strtoupper((string) ($transaction['payment_currency'] ?? ''));
            $expectedCurrency = strtoupper((string) $order->currency);
            if (! is_numeric($paidAmount)
                || abs((float) $paidAmount - $expectedAmount) >= 0.005
                || ($paidCurrency !== '' && $paidCurrency !== $expectedCurrency)) {
                Log::warning('PayWay QR payment not applied: amount or currency mismatch.', [
                    'order_id' => $order->id,
                    'tran_id' => $tranId,
                    'expected_amount' => $expectedAmount,
                    'received_amount' => $paidAmount,
                    'expected_currency' => $expectedCurrency,
                    'received_currency' => $paidCurrency ?: null,
                ]);

                return false;
            }

            DB::transaction(function () use ($order, $attempt, $tranId): void {
                $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
                if ($lockedOrder->payment_status === 'paid') {
                    return;
                }

                if ($lockedOrder->tran_id !== $tranId) {
                    return;
                }

                if (Order::query()->where('payment_reference', $tranId)
                    ->where('id', '!=', $lockedOrder->id)->exists()) {
                    Log::warning('PayWay QR transaction is already linked to another order.', [
                        'order_id' => $lockedOrder->id,
                        'tran_id' => $tranId,
                    ]);

                    return;
                }

                $lockedOrder->update([
                    'status' => 'paid',
                    'payment_status' => 'paid',
                    'payment_provider' => 'payway',
                    'payment_reference' => $tranId,
                    'paid_at' => now(),
                ]);
                $lockedOrder->sellerOrders()->update(['payment_status' => 'paid']);
                PaymentTransaction::query()->whereKey($attempt->id)->update([
                    'status' => 'paid',
                    'paid_at' => now(),
                ]);
            });

            return $order->fresh()?->payment_status === 'paid';
        } catch (Throwable $exception) {
            Log::warning('PayWay QR payment status check failed.', [
                'order_id' => $order->id,
                'tran_id' => $order->tran_id,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Recover a completed Payment Link order when PayWay could not deliver its
     * callback. This checks PayWay's authenticated link details before changing
     * local state; it never trusts the client or the callback URL response.
     */
    public function syncPaymentLinkIfPaid(Order $order): bool
    {
        if ($order->payment_method !== 'payway' || $order->payment_status === 'paid') {
            return $order->payment_status === 'paid';
        }

        try {
            $attempts = $order->paymentTransactions()
                ->where('provider', 'payway')
                ->where('kind', 'payment')
                ->latest()
                ->get();

            foreach ($attempts as $attempt) {
                $linkId = (string) ($attempt->response_data['payway_link_id'] ?? '');
                if ($linkId === '') {
                    continue;
                }

                $link = $this->paymentLinkDetails($linkId);
                if ($link === null) {
                    continue;
                }

                $expectedAmount = (float) $this->formatAmount((float) $order->total_amount, (string) $order->currency);
                $receivedAmount = $link['total_amount'] ?? null;
                $originalAmount = $link['total_amount_org'] ?? $receivedAmount;
                $refundAmount = $link['total_refund'] ?? 0;
                $receivedCurrency = strtoupper((string) ($link['currency'] ?? ''));
                $expectedCurrency = strtoupper((string) $order->currency);
                $completedTransactions = (int) ($link['total_trxn'] ?? 0);
                $linkStatus = strtoupper((string) ($link['status'] ?? ''));
                $paymentLimit = (int) ($link['payment_limit'] ?? 0);

                // Sandbox link details can still say OPEN after a completed
                // one-time transaction, so require the configured limit,
                // completed count, gross amount, net amount, and currency.
                if ($paymentLimit < 1
                    || $completedTransactions < $paymentLimit
                    || ! is_numeric($receivedAmount)
                    || abs((float) $receivedAmount - $expectedAmount) >= 0.005
                    || ! is_numeric($originalAmount)
                    || abs((float) $originalAmount - $expectedAmount) >= 0.005
                    || ! is_numeric($refundAmount)
                    || abs((float) $refundAmount) >= 0.005
                    || $receivedCurrency !== $expectedCurrency) {
                    Log::info('PayWay payment link is not confirmed paid for this order.', [
                        'order_id' => $order->id,
                        'link_status' => $linkStatus,
                        'payment_limit' => $paymentLimit,
                        'total_trxn' => $completedTransactions,
                        'expected_amount' => $expectedAmount,
                        'original_amount' => $originalAmount,
                        'received_amount' => $receivedAmount,
                        'refund_amount' => $refundAmount,
                        'expected_currency' => $expectedCurrency,
                        'received_currency' => $receivedCurrency ?: null,
                    ]);

                    continue;
                }

                DB::transaction(function () use ($order, $attempt, $link): void {
                    $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
                    if ($lockedOrder->payment_status === 'paid') {
                        return;
                    }

                    $lockedPayment = PaymentTransaction::query()->lockForUpdate()->findOrFail($attempt->id);
                    if ($lockedPayment->order_id !== $lockedOrder->id
                        || $lockedPayment->provider !== 'payway'
                        || $lockedPayment->kind !== 'payment') {
                        return;
                    }

                    $responseData = $lockedPayment->response_data ?? [];
                    $responseData['verified_link_details'] = [
                        'status' => $link['status'] ?? null,
                        'total_trxn' => $link['total_trxn'] ?? null,
                        'total_amount' => $link['total_amount'] ?? null,
                        'currency' => $link['currency'] ?? null,
                        'verified_at' => now()->toIso8601String(),
                    ];

                    $lockedOrder->update([
                        'status' => 'paid',
                        'payment_status' => 'paid',
                        'payment_provider' => 'payway',
                        'paid_at' => now(),
                    ]);
                    $lockedOrder->sellerOrders()->update(['payment_status' => 'paid']);
                    $lockedPayment->update([
                        'status' => 'paid',
                        'paid_at' => now(),
                        'response_data' => $responseData,
                    ]);
                    Log::info('PayWay order marked paid from verified payment link details.', [
                        'order_id' => $lockedOrder->id,
                        'payment_transaction_id' => $lockedPayment->id,
                    ]);
                });

                return true;
            }
        } catch (Throwable $exception) {
            Log::warning('PayWay payment link status recovery failed.', [
                'order_id' => $order->id,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
        }

        return false;
    }

    private function paymentLinkDetails(string $linkId): ?array
    {
        $this->assertConfigured();
        $requestTime = gmdate('YmdHis');
        $merchantId = (string) config('services.payway.merchant_id');
        $merchantAuth = $this->encryptMerchantAuth(json_encode([
            'mc_id' => $merchantId,
            'id' => $linkId,
        ], JSON_THROW_ON_ERROR));
        $payload = [
            'request_time' => $requestTime,
            'merchant_id' => $merchantId,
            'merchant_auth' => $merchantAuth,
            'hash' => base64_encode(hash_hmac(
                'sha512',
                $requestTime.$merchantId.$merchantAuth,
                (string) config('services.payway.api_key'),
                true,
            )),
        ];

        $response = $this->request()->post(
            $this->endpoint('api/merchant-portal/merchant-access/payment-link/detail'),
            $payload,
        );
        $data = $response->json() ?? [];
        $status = is_array($data['status'] ?? null) ? $data['status'] : [];
        $details = is_array($data['data'] ?? null) ? $data['data'] : [];
        Log::info('PayWay payment link details response.', [
            'http_status' => $response->status(),
            'status_code' => $status['code'] ?? null,
            'link_status' => $details['status'] ?? null,
            'total_trxn' => $details['total_trxn'] ?? null,
            'trace_id' => $status['trace_id'] ?? $data['trace_id'] ?? null,
        ]);

        if (! $response->successful()
            || (string) ($status['code'] ?? '') !== '00'
            || ! hash_equals($linkId, (string) ($details['id'] ?? ''))) {
            return null;
        }

        return $details;
    }

    public function handleCallback(array $payload): void
    {
        $paymentTranId = trim((string) ($payload['tran_id'] ?? ''));
        $merchantReference = trim((string) ($payload['merchant_ref_no'] ?? ''));
        Log::info('PayWay callback received.', [
            'tran_id' => $paymentTranId,
            'merchant_ref_no' => $merchantReference,
            'status' => $payload['status'] ?? null,
        ]);

        try {
            $orderReference = $merchantReference !== '' ? $merchantReference : $paymentTranId;
            if ($paymentTranId === '' || $orderReference === '') {
                Log::warning('PayWay callback ignored: missing transaction/reference ID.');

                return;
            }

            // Look up the specific payment attempt first. An order may have
            // received a replacement link after its callback URL changed.
            $payment = PaymentTransaction::query()
                ->where('provider', 'payway')
                ->where('kind', 'payment')
                ->where('provider_reference', $orderReference)
                ->first();
            $order = $payment?->order ?? Order::query()->where('tran_id', $orderReference)->first();
            if (! $order) {
                Log::warning('PayWay callback ignored: no order matches merchant reference.', [
                    'merchant_ref_no' => $orderReference,
                ]);

                return;
            }
            if ($order->payment_status === 'paid') {
                return; // repeated callback for an already-settled order
            }

            // Do not trust the callback alone; confirm the transaction with PayWay.
            $transaction = $this->verifiedTransaction($paymentTranId);
            if ($transaction === null) {
                Log::warning('PayWay callback not applied: transaction is not APPROVED.', [
                    'order_id' => $order->id,
                    'tran_id' => $paymentTranId,
                ]);

                return;
            }

            $expectedAmount = (float) $this->formatAmount((float) $order->total_amount, (string) $order->currency);
            $paidAmount = $transaction['original_amount'] ?? $transaction['total_amount'] ?? null;
            $paidCurrency = strtoupper((string) ($transaction['payment_currency'] ?? ''));
            $expectedCurrency = strtoupper((string) $order->currency);
            if (! is_numeric($paidAmount)
                || abs((float) $paidAmount - $expectedAmount) >= 0.005
                || ($paidCurrency !== '' && $paidCurrency !== $expectedCurrency)) {
                Log::warning('PayWay callback not applied: amount or currency mismatch.', [
                    'order_id' => $order->id,
                    'tran_id' => $paymentTranId,
                    'expected_amount' => $expectedAmount,
                    'received_amount' => $paidAmount,
                    'expected_currency' => $expectedCurrency,
                    'received_currency' => $paidCurrency ?: null,
                ]);

                return;
            }

            DB::transaction(function () use ($order, $payment, $orderReference, $paymentTranId): void {
                $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
                if ($lockedOrder->payment_status === 'paid') {
                    return;
                }

                $lockedPayment = $payment
                    ? PaymentTransaction::query()->lockForUpdate()->findOrFail($payment->id)
                    : $lockedOrder->paymentTransactions()
                        ->where('provider', 'payway')
                        ->where('kind', 'payment')
                        ->where('provider_reference', $orderReference)
                        ->lockForUpdate()
                        ->first();
                if ($lockedPayment && ($lockedPayment->order_id !== $lockedOrder->id
                    || $lockedPayment->provider_reference !== $orderReference)) {
                    Log::warning('PayWay callback ignored: payment attempt/order reference mismatch.', [
                        'order_id' => $lockedOrder->id,
                        'merchant_ref_no' => $orderReference,
                    ]);

                    return;
                }

                $alreadyApplied = Order::query()
                    ->where('payment_reference', $paymentTranId)
                    ->where('id', '!=', $lockedOrder->id)
                    ->exists();
                if ($alreadyApplied) {
                    Log::warning('PayWay callback ignored: transaction is already linked to another order.', [
                        'tran_id' => $paymentTranId,
                    ]);

                    return;
                }

                $lockedOrder->update([
                    'status' => 'paid',
                    'payment_status' => 'paid',
                    'payment_provider' => 'payway',
                    'payment_reference' => $paymentTranId,
                    'paid_at' => now(),
                ]);
                $lockedOrder->sellerOrders()->update(['payment_status' => 'paid']);
                if ($lockedPayment) {
                    $lockedPayment->update(['status' => 'paid', 'paid_at' => now()]);
                }
                Log::info('PayWay order marked paid.', [
                    'order_id' => $lockedOrder->id,
                    'tran_id' => $paymentTranId,
                ]);
            });
        } catch (Throwable $exception) {
            Log::warning('PayWay callback could not be processed.', [
                'tran_id' => $paymentTranId,
                'merchant_ref_no' => $merchantReference,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    private function encryptMerchantAuth(string $merchantAuthData): string
    {
        $publicKey = str_replace('\\n', "\n", (string) config('services.payway.rsa_public_key'));
        $key = openssl_pkey_get_public($publicKey);
        if ($key === false) {
            throw ValidationException::withMessages([
                'payment' => 'Configure PAYWAY_RSA_PUBLIC_KEY with the public key provided by ABA PayWay.',
            ]);
        }

        $encrypted = '';
        foreach (str_split($merchantAuthData, 117) as $chunk) {
            if (! openssl_public_encrypt($chunk, $encryptedChunk, $key)) {
                throw ValidationException::withMessages(['payment' => 'PayWay merchant data encryption failed.']);
            }
            $encrypted .= $encryptedChunk;
        }

        return base64_encode($encrypted);
    }

    private function isPayWayPaymentLink(string $paymentLink): bool
    {
        $url = parse_url($paymentLink);
        $host = strtolower((string) ($url['host'] ?? ''));

        return ($url['scheme'] ?? '') === 'https'
            && in_array($host, ['link-sandbox.payway.com.kh', 'dpayment-euat.payway.com.kh'], true);
    }

    private function newTransactionId(): string
    {
        do {
            $tranId = 'PW'.Str::upper(Str::random(18));
        } while (Order::query()->where('tran_id', $tranId)->exists());

        return $tranId;
    }

    private function formatAmount(float $amount, string $currency): string
    {
        if ($amount < (strtoupper($currency) === 'KHR' ? 100 : 0.01)) {
            throw ValidationException::withMessages(['payment' => 'PayWay amount is below the minimum for this currency.']);
        }

        return strtoupper($currency) === 'KHR'
            ? (string) (int) round($amount)
            : number_format($amount, 2, '.', '');
    }

    private function assertConfigured(): void
    {
        if (! filled(config('services.payway.merchant_id')) || ! filled(config('services.payway.api_key'))) {
            throw ValidationException::withMessages(['payment' => 'Configure the PayWay Sandbox Merchant ID and API Key in Laravel .env.']);
        }
        if (rtrim((string) config('services.payway.base_url'), '/') !== 'https://checkout-sandbox.payway.com.kh') {
            throw ValidationException::withMessages(['payment' => 'This integration is configured for PayWay Sandbox only.']);
        }
    }

    private function request(): PendingRequest
    {
        return Http::acceptJson()->asJson()->timeout(30);
    }

    private function endpoint(string $path): string
    {
        return rtrim((string) config('services.payway.base_url'), '/').'/'.$path;
    }
}

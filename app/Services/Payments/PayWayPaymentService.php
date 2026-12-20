<?php

namespace App\Services\Payments;

use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Services\Finance\SellerFinanceService;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class PayWayPaymentService
{
    public function __construct(private readonly SellerFinanceService $finance) {}

    public function configured(): bool
    {
        return filled(config('services.payway.merchant_id'))
            && filled(config('services.payway.api_key'));
    }

    /** Begin one PayWay checkout for the complete multi-seller parent order. */
    public function startCheckout(Order $order): array
    {
        $this->assertConfigured();
        $environment = $this->environment();
        $baseUrl = rtrim((string) config('services.payway.base_url'), '/');

        if ($order->payment_method !== 'payway' || $order->payment_status === 'paid') {
            throw ValidationException::withMessages(['payment' => 'This order is not awaiting PayWay payment.']);
        }

        $payment = $order->paymentTransactions()
            ->where('provider', 'payway')
            ->where('kind', 'payment')
            ->where('status', 'pending')
            ->latest()
            ->first();

        // Never reuse a QR created for the other PayWay environment.
        if ($payment && ($payment->request_data['payway_base_url'] ?? null) !== $baseUrl) {
            $payment->update(['status' => 'failed']);
            $payment = null;
        }

        if ($payment && filled($payment->response_data['checkout_html'] ?? null)) {
            return [
                'transaction_id' => $payment->provider_reference,
                'checkout_html' => $payment->response_data['checkout_html'],
                'checkout_base_url' => $baseUrl,
                'environment' => $environment,
            ];
        }
        if ($payment && filled($payment->response_data['checkout_url'] ?? null)) {
            return [
                'transaction_id' => $payment->provider_reference,
                'checkout_url' => $payment->response_data['checkout_url'],
                'abapay_deeplink' => $payment->response_data['abapay_deeplink'] ?? null,
                'checkout_base_url' => $baseUrl,
                'environment' => $environment,
            ];
        }
        if ($payment
            && filled($payment->response_data['qr_image'] ?? null)
            && (config('services.payway.payment_option') !== 'abapay_khqr_deeplink'
                || filled($payment->response_data['checkout_url'] ?? null))) {
            return [
                'transaction_id' => $payment->provider_reference,
                'qr_image' => $payment->response_data['qr_image'],
                'qr_string' => $payment->response_data['qr_string'] ?? null,
                'abapay_deeplink' => $payment->response_data['abapay_deeplink'] ?? null,
                'checkout_url' => $payment->response_data['checkout_url'] ?? null,
                'checkout_base_url' => $baseUrl,
                'environment' => $environment,
            ];
        }

        $transactionId = 'ST'.$order->id.Str::upper(Str::random(8));
        $payment = $order->paymentTransactions()->create([
            'kind' => 'payment',
            'provider' => 'payway',
            'provider_reference' => $transactionId,
            'amount' => $order->total_amount,
            'currency' => $order->currency ?: 'USD',
            'status' => 'pending',
            'request_data' => ['order_id' => $order->id, 'amount' => (string) number_format((float) $order->total_amount, 2, '.', ''), 'currency' => $order->currency ?: 'USD', 'payway_base_url' => $baseUrl],
        ]);

        $params = $this->purchaseParameters($order, $transactionId);
        try {
            $response = $this->request()->asMultipart()->post($this->endpoint('api/payment-gateway/v1/payments/purchase'), $params);
            if (! $response->successful()) {
                $gatewayBody = $response->json();
                $safeDetails = [];
                if (is_array($gatewayBody)) {
                    foreach (['status', 'code', 'error_code', 'message', 'description', 'error'] as $key) {
                        if (isset($gatewayBody[$key]) && is_scalar($gatewayBody[$key])) {
                            $safeDetails[$key] = Str::limit((string) $gatewayBody[$key], 300);
                        }
                    }
                }
                $bodyExcerpt = trim(preg_replace('/\s+/', ' ', strip_tags($response->body())) ?? '');
                $bodyExcerpt = preg_replace('/(?i)(api[_ -]?key|merchant[_ -]?id|hash|authorization|token|password)(["\s:=]+)[^,"\s<}]+/', '$1$2[REDACTED]', $bodyExcerpt) ?? '';
                Log::warning('PayWay checkout request was rejected.', [
                    'http_status' => $response->status(),
                    'content_type' => $response->header('Content-Type'),
                    'gateway_details' => $safeDetails ?: 'No safe error details returned.',
                    'body_excerpt' => Str::limit($bodyExcerpt, 400),
                ]);
                throw new RuntimeException('PayWay '.$environment.' rejected the checkout request (HTTP '.$response->status().').');
            }

            $html = $response->body();
            $decoded = json_decode($html, true);
            if (is_array($decoded)) {
                $qrImage = $decoded['qrImage'] ?? $decoded['qr_image'] ?? $decoded['data']['qrImage'] ?? null;
                $qrString = $decoded['qrString'] ?? $decoded['qr_string'] ?? $decoded['data']['qrString'] ?? null;
                $deepLink = $decoded['abapay_deeplink'] ?? $decoded['data']['abapay_deeplink'] ?? null;
                $checkoutUrl = $decoded['checkout_qr_url'] ?? $decoded['data']['checkout_qr_url'] ?? null;
                $checkoutUri = is_string($checkoutUrl) ? parse_url($checkoutUrl) : false;
                $configuredHost = parse_url((string) config('services.payway.base_url'), PHP_URL_HOST);
                if ($checkoutUri !== false
                    && ($checkoutUri['scheme'] ?? null) === 'https'
                    && ($checkoutUri['host'] ?? null) === $configuredHost) {
                    $checkoutUrl = (string) $checkoutUrl;
                } else {
                    $checkoutUrl = null;
                }
                if (is_string($qrImage) && str_starts_with($qrImage, 'data:image/')) {
                    $payment->update([
                        'request_data' => ['order_id' => $order->id, 'amount' => $params['amount'], 'currency' => $params['currency'], 'req_time' => $params['req_time'], 'payway_base_url' => $baseUrl],
                        'response_data' => [
                            'checkout_created' => true,
                            'checkout_type' => 'qr',
                            'environment' => $environment,
                            'qr_image' => $qrImage,
                            'qr_string' => is_string($qrString) ? $qrString : null,
                            'abapay_deeplink' => is_string($deepLink) ? $deepLink : null,
                            'checkout_url' => $checkoutUrl,
                        ],
                    ]);

                    return [
                        'transaction_id' => $transactionId,
                        'qr_image' => $qrImage,
                        'qr_string' => is_string($qrString) ? $qrString : null,
                        'abapay_deeplink' => is_string($deepLink) ? $deepLink : null,
                        'checkout_url' => $checkoutUrl,
                        'checkout_base_url' => $baseUrl,
                        'environment' => $environment,
                    ];
                }
                if (is_string($checkoutUrl)) {
                    $payment->update([
                        'request_data' => ['order_id' => $order->id, 'amount' => $params['amount'], 'currency' => $params['currency'], 'req_time' => $params['req_time'], 'payway_base_url' => $baseUrl],
                        'response_data' => [
                            'checkout_created' => true,
                            'checkout_type' => 'hosted_qr',
                            'environment' => $environment,
                            'qr_string' => is_string($qrString) ? $qrString : null,
                            'abapay_deeplink' => is_string($deepLink) ? $deepLink : null,
                            'checkout_url' => $checkoutUrl,
                        ],
                    ]);

                    return [
                        'transaction_id' => $transactionId,
                        'checkout_url' => $checkoutUrl,
                        'qr_string' => is_string($qrString) ? $qrString : null,
                        'abapay_deeplink' => is_string($deepLink) ? $deepLink : null,
                        'checkout_base_url' => $baseUrl,
                        'environment' => $environment,
                    ];
                }
                $html = $decoded['checkout_html'] ?? $decoded['data']['checkout_html'] ?? '';
            }
            if (! is_string($html) || ! str_contains(strtolower($html), '<html')) {
                $responseExcerpt = trim(preg_replace('/\s+/', ' ', strip_tags($response->body())) ?? '');
                $responseExcerpt = preg_replace('/(?i)(api[_ -]?key|merchant[_ -]?id|hash|authorization|token|password)(["\s:=]+)[^,"\s<}]+/', '$1$2[REDACTED]', $responseExcerpt) ?? '';
                Log::warning('PayWay returned an unrecognized checkout response.', [
                    'http_status' => $response->status(),
                    'content_type' => $response->header('Content-Type'),
                    'body_excerpt' => Str::limit($responseExcerpt, 500),
                ]);
                throw new RuntimeException('PayWay did not return a supported checkout response. Check the API response and merchant settings.');
            }

            $payment->update([
                'request_data' => ['order_id' => $order->id, 'amount' => $params['amount'], 'currency' => $params['currency'], 'req_time' => $params['req_time'], 'payway_base_url' => $baseUrl],
                // Do not keep the HTML response in financial records; send it to the authenticated app once.
                'response_data' => ['checkout_created' => true],
            ]);

            return [
                'transaction_id' => $transactionId,
                'checkout_html' => $html,
                'checkout_base_url' => $baseUrl,
                'environment' => $environment,
            ];
        } catch (\Throwable $exception) {
            report($exception);
            $payment->update(['status' => 'failed', 'response_data' => ['checkout_created' => false]]);
            throw ValidationException::withMessages(['payment' => 'Could not start PayWay checkout. Check the credentials and settings for the selected environment.']);
        }
    }

    /** Check the gateway directly; the app never decides a payment is paid by itself. */
    public function checkOrder(Order $order): bool
    {
        $this->assertConfigured();
        if ($order->payment_status === 'paid') {
            return true;
        }

        $payment = $order->paymentTransactions()
            ->where('provider', 'payway')->where('kind', 'payment')
            ->whereIn('status', ['pending', 'failed'])->latest()->first();
        if (! $payment) {
            return false;
        }

        $reqTime = gmdate('YmdHis');
        $merchantId = config('services.payway.merchant_id');
        $hash = base64_encode(hash_hmac('sha512', $reqTime.$merchantId.$payment->provider_reference, config('services.payway.api_key'), true));
        $response = $this->request()->asJson()->post($this->endpoint('api/payment-gateway/v1/payments/check-transaction-2'), [
            'req_time' => $reqTime,
            'merchant_id' => $merchantId,
            'tran_id' => $payment->provider_reference,
            'hash' => $hash,
        ]);
        if (! $response->successful()) {
            throw ValidationException::withMessages(['payment' => 'PayWay could not confirm this payment yet. Please try again shortly.']);
        }

        $data = $response->json() ?? [];
        $payment->update(['response_data' => ['last_status_check' => $data]]);
        if ($this->isSuccessful($data)) {
            $this->markPaid($payment, $data);

            return true;
        }

        return false;
    }

    /** Verify and handle the signed server-to-server notification from PayWay. */
    public function handleCallback(array $payload, string $signature): bool
    {
        $this->assertConfigured();
        if ($signature === '') {
            abort(401, 'Missing PayWay callback signature.');
        }

        $signedPayload = $payload;
        ksort($signedPayload);
        $beforeHash = '';
        foreach ($signedPayload as $value) {
            $beforeHash .= is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string) $value;
        }
        $expected = base64_encode(hash_hmac('sha512', $beforeHash, config('services.payway.api_key'), true));
        if (! hash_equals($expected, $signature)) {
            abort(401, 'Invalid PayWay callback signature.');
        }

        $transactionId = (string) ($payload['tran_id'] ?? '');
        $payment = PaymentTransaction::query()->where('provider', 'payway')->where('kind', 'payment')->where('provider_reference', $transactionId)->first();
        if (! $payment) {
            return false;
        }
        if ($this->isSuccessful($payload)) {
            $expectedAmount = number_format((float) $payment->amount, 2, '.', '');
            $actualAmount = number_format((float) ($payload['total_amount'] ?? $payload['payment_amount'] ?? -1), 2, '.', '');
            if ($expectedAmount !== $actualAmount || strtoupper((string) ($payload['original_currency'] ?? $payment->currency)) !== strtoupper($payment->currency)) {
                abort(422, 'PayWay callback amount or currency does not match this order.');
            }
            $this->markPaid($payment, $payload);
        }

        return true;
    }

    public function refund(Order $order, float $amount, string $transactionId): PaymentResult
    {
        $this->assertConfigured();
        $rsaKey = config('services.payway.rsa_public_key');
        if (! filled($rsaKey)) {
            throw ValidationException::withMessages(['refund' => 'Add PAYWAY_RSA_PUBLIC_KEY from your Sandbox credentials before testing PayWay refunds.']);
        }

        $requestTime = gmdate('YmdHis');
        $merchantId = config('services.payway.merchant_id');
        $merchantAuthData = json_encode(['mc_id' => $merchantId, 'tran_id' => $transactionId, 'refund_amount' => number_format($amount, 2, '.', '')], JSON_THROW_ON_ERROR);
        $merchantAuth = $this->rsaEncrypt($merchantAuthData, $rsaKey);
        $hash = base64_encode(hash_hmac('sha512', $requestTime.$merchantId.$merchantAuth, config('services.payway.api_key'), true));
        $response = $this->request()->asJson()->post($this->endpoint('api/merchant-portal/merchant-access/online-transaction/refund'), [
            'request_time' => $requestTime, 'merchant_id' => $merchantId, 'merchant_auth' => $merchantAuth, 'hash' => $hash,
        ]);
        $data = $response->json() ?? ['body' => $response->body()];
        $success = $response->successful() && $this->isSuccessful($data);

        return new PaymentResult(
            status: $success ? 'refunded' : 'failed',
            reference: (string) ($data['refund_tran_id'] ?? $data['tran_id'] ?? ('PAYWAY-REFUND-'.$order->id.'-'.Str::upper(Str::random(5)))),
            requestData: ['original_transaction_id' => $transactionId, 'refund_amount' => $amount],
            responseData: $data,
        );
    }

    public function markPaid(PaymentTransaction $payment, array $responseData): void
    {
        DB::transaction(function () use ($payment, $responseData): void {
            $lockedPayment = PaymentTransaction::query()->lockForUpdate()->findOrFail($payment->id);
            if ($lockedPayment->status === 'paid') {
                return;
            }
            $order = Order::query()->lockForUpdate()->findOrFail($lockedPayment->order_id);
            $lockedPayment->update(['status' => 'paid', 'paid_at' => now(), 'response_data' => $responseData]);
            $order->update(['payment_status' => 'paid', 'payment_provider' => 'payway', 'payment_reference' => $lockedPayment->provider_reference, 'paid_at' => now()]);
            foreach ($order->sellerOrders()->lockForUpdate()->get() as $sellerOrder) {
                $sellerOrder->update(['payment_status' => 'paid']);
                if ($sellerOrder->status === 'delivered') {
                    $this->finance->postSellerEarnings($sellerOrder->refresh());
                }
            }
        });
    }

    private function purchaseParameters(Order $order, string $transactionId): array
    {
        $merchantId = config('services.payway.merchant_id');
        $reqTime = gmdate('YmdHis');
        $nameParts = preg_split('/\s+/', trim((string) $order->user?->name), 2) ?: [];
        $phone = preg_replace('/\D+/', '', (string) ($order->delivery_phone ?? $order->user?->phone ?? '')) ?? '';
        if (str_starts_with($phone, '00855')) {
            $phone = '0'.substr($phone, 5);
        } elseif (str_starts_with($phone, '855')) {
            $phone = '0'.substr($phone, 3);
        }
        // PayWay's purchase API marks phone optional; use Cambodian local mobile/landline format when supplied.
        if (! preg_match('/^0\d{8,9}$/', $phone)) {
            $phone = '';
        }
        $items = base64_encode(json_encode($order->items->map(fn ($item) => [
            'name' => $item->product_name,
            'quantity' => $item->quantity,
            'price' => number_format((float) $item->price, 2, '.', ''),
        ])->values()->all(), JSON_THROW_ON_ERROR));
        $returnDeeplink = base64_encode(json_encode([
            'ios_scheme' => 'sabaytinh://payment-result?order_id='.$order->id,
            'android_scheme' => 'sabaytinh://payment-result?order_id='.$order->id,
        ], JSON_THROW_ON_ERROR));

        $params = [
            'req_time' => $reqTime,
            'merchant_id' => $merchantId,
            'tran_id' => $transactionId,
            'amount' => number_format((float) $order->total_amount, 2, '.', ''),
            'firstname' => $nameParts[0] ?? 'Customer',
            'lastname' => $nameParts[1] ?? '',
            'email' => (string) ($order->user?->email ?? ''),
            'type' => 'purchase',
            // Sandbox can use hosted KHQR or hosted test-card checkout.
            'payment_option' => config('services.payway.payment_option', 'abapay_khqr_deeplink'),
            'items' => $items,
            // Orders currently have no separate delivery fee; PayWay expects a numeric shipping amount.
            'shipping' => '0.00',
            'currency' => $order->currency ?: 'USD',
            'return_url' => config('services.payway.return_url') ? base64_encode(config('services.payway.return_url')) : '',
            'cancel_url' => '',
            'continue_success_url' => '',
            'return_deeplink' => $returnDeeplink,
            'custom_fields' => '',
            'return_params' => base64_encode(json_encode(['order_id' => $order->id], JSON_THROW_ON_ERROR)),
            'payout' => '',
            'lifetime' => '30',
            'additional_params' => '',
            'google_pay_token' => '',
            'skip_success_page' => '0',
            'credit_narration' => '',
            'debit_narration' => '',
            // PayWay documents "hosted_view" for hosted checkout in mobile apps.
            'view_type' => 'hosted_view',
        ];
        if ($phone !== '') {
            $params['phone'] = $phone;
        }

        $hashFields = ['req_time', 'merchant_id', 'tran_id', 'amount', 'items', 'shipping', 'firstname', 'lastname', 'email', 'phone', 'type', 'payment_option', 'return_url', 'cancel_url', 'continue_success_url', 'return_deeplink', 'currency', 'custom_fields', 'return_params', 'payout', 'lifetime', 'additional_params', 'google_pay_token', 'skip_success_page', 'credit_narration', 'debit_narration'];
        $beforeHash = implode('', array_map(fn ($field) => $params[$field] ?? '', $hashFields));
        $params['hash'] = base64_encode(hash_hmac('sha512', $beforeHash, config('services.payway.api_key'), true));

        return $params;
    }

    private function request(): PendingRequest
    {
        return Http::acceptJson()->timeout(30)->retry(1, 300);
    }

    private function endpoint(string $path): string
    {
        return rtrim(config('services.payway.base_url'), '/').'/'.$path;
    }

    private function environment(): string
    {
        return parse_url((string) config('services.payway.base_url'), PHP_URL_HOST) === 'checkout.payway.com.kh'
            ? 'production'
            : 'sandbox';
    }

    private function assertConfigured(): void
    {
        if (! $this->configured()) {
            throw ValidationException::withMessages(['payment' => 'PayWay is not configured for the selected environment. Add the matching Merchant ID and API Key to the Laravel .env file.']);
        }
    }

    private function isSuccessful(array $data): bool
    {
        // Check Transaction wraps the transaction fields in `data`, while its
        // top-level `status` is an API response object (for example {code: "00", ...}).
        // Only inspect the transaction fields when deciding whether money was paid.
        $transaction = is_array($data['data'] ?? null) ? $data['data'] : $data;
        $paymentStatus = $transaction['payment_status'] ?? null;

        if (is_scalar($paymentStatus) && strtoupper((string) $paymentStatus) === 'APPROVED') {
            return true;
        }

        // Purchase callbacks use a flat `status: "0"` plus a transaction ID.
        // Do not treat Check Transaction's nested API status code as payment approval.
        $callbackStatus = $data['status'] ?? null;

        return array_key_exists('tran_id', $data)
            && is_scalar($callbackStatus)
            && (string) $callbackStatus === '0';
    }

    private function rsaEncrypt(string $plainText, string $publicKey): string
    {
        $key = openssl_pkey_get_public($publicKey);
        if ($key === false) {
            throw ValidationException::withMessages(['refund' => 'PAYWAY_RSA_PUBLIC_KEY is not a valid RSA public key.']);
        }
        $details = openssl_pkey_get_details($key);
        $chunkSize = (int) ($details['bits'] / 8) - 11;
        $encrypted = '';
        foreach (str_split($plainText, $chunkSize) as $chunk) {
            if (! openssl_public_encrypt($chunk, $part, $key)) {
                throw ValidationException::withMessages(['refund' => 'Could not encrypt the PayWay refund request.']);
            }
            $encrypted .= $part;
        }

        return base64_encode($encrypted);
    }
}

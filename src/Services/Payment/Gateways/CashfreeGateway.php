<?php

namespace Tekwing\MultiPay\Services\Payment\Gateways;

use Exception;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tekwing\MultiPay\Contracts\Payable;
use Tekwing\MultiPay\Contracts\PaymentGatewayInterface;
use Tekwing\MultiPay\Events\PaymentFailed;
use Tekwing\MultiPay\Events\PaymentSucceeded;
use Tekwing\MultiPay\Models\Payment;
use Tekwing\MultiPay\Models\PaymentGateway;
use Throwable;

class CashfreeGateway implements PaymentGatewayInterface
{
    public function __construct(
        protected ?PaymentGateway $gatewayModel = null
    ) {}

    protected function gateway(): PaymentGateway
    {
        if ($this->gatewayModel) {
            return $this->gatewayModel;
        }

        $this->gatewayModel = PaymentGateway::query()
            ->where('code', 'cashfree')
            ->where('status', true)
            ->firstOrFail();

        return $this->gatewayModel;
    }

    protected function environment(?PaymentGateway $gateway = null): string
    {
        $gateway = $gateway ?? $this->gateway();
        $env = strtolower((string) ($gateway->credentials['environment'] ?? 'sandbox'));

        return $env === 'production' ? 'production' : 'sandbox';
    }

    protected function baseUrl(?PaymentGateway $gateway = null): string
    {
        return $this->environment($gateway) === 'production'
            ? 'https://api.cashfree.com/pg'
            : 'https://sandbox.cashfree.com/pg';
    }

    protected function client(?PaymentGateway $gateway = null): PendingRequest
    {
        $gateway = $gateway ?? $this->gateway();
        $credentials = $gateway->credentials ?? [];

        $appId = $credentials['app_id'] ?? $credentials['client_id'] ?? null;
        $secretKey = $credentials['secret_key'] ?? $credentials['client_secret'] ?? null;
        $apiVersion = $credentials['api_version'] ?? '2023-08-01';

        if (empty($appId) || empty($secretKey)) {
            throw new Exception('Cashfree API credentials are not configured.');
        }

        return Http::baseUrl($this->baseUrl($gateway))
            ->withHeaders([
                'x-client-id' => $appId,
                'x-client-secret' => $secretKey,
                'x-api-version' => $apiVersion,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->timeout(30);
    }

    protected function resolveCustomerDetails(Payment $payment, Payable $payable): array
    {
        $user = auth()->user();

        $customerId = (string) ($user?->getKey() ?? $payable->customer_id ?? 'cust_' . $payment->id);
        $customerName = (string) ($user?->name ?? $payable->customer_name ?? 'Customer');
        $customerEmail = (string) ($user?->email ?? $payable->customer_email ?? '');
        $customerPhone = (string) ($user?->phone ?? $payable->customer_phone ?? '9999999999');

        $details = [
            'customer_id' => preg_replace('/[^a-zA-Z0-9_-]/', '_', $customerId) ?: 'cust_' . $payment->id,
            'customer_name' => $customerName,
            'customer_phone' => preg_replace('/[^0-9+]/', '', $customerPhone) ?: '9999999999',
        ];

        if ($customerEmail !== '' && filter_var($customerEmail, FILTER_VALIDATE_EMAIL)) {
            $details['customer_email'] = $customerEmail;
        }

        return $details;
    }

    protected function extractHeader(array $headers, string $name): ?string
    {
        $target = strtolower($name);

        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) === $target) {
                if (is_array($value)) {
                    return isset($value[0]) ? (string) $value[0] : null;
                }

                return (string) $value;
            }
        }

        return null;
    }

    public function initiate(Payment $payment, Payable $payable): array
    {
        $gateway = $this->gateway();
        $amount = round($payable->getPayableAmount(), 2);
        $currency = strtoupper(trim($payable->getPayableCurrency() ?: 'INR'));
        $description = $payable->getPayableDescription();

        $orderId = 'order_' . $payment->id . '_' . Str::lower(Str::random(6));

        $payload = [
            'order_id' => $orderId,
            'order_amount' => $amount,
            'order_currency' => $currency,
            'order_note' => Str::limit($description, 200, ''),
            'customer_details' => $this->resolveCustomerDetails($payment, $payable),
        ];

        if (Route::has('payment.success')) {
            $payload['order_meta'] = [
                'return_url' => route('payment.success') . '?order_id={order_id}',
            ];
        }

        $response = $this->client($gateway)->post('/orders', $payload);

        if (!$response->successful()) {
            throw new Exception('Cashfree order creation failed: ' . $response->body());
        }

        $data = $response->json();

        $payment->update([
            'gateway_order_id' => $data['order_id'] ?? $orderId,
        ]);

        return [
            'gateway' => 'cashfree',
            'order_id' => $data['order_id'] ?? $orderId,
            'payment_session_id' => $data['payment_session_id'] ?? null,
            'environment' => $this->environment($gateway),
            'amount' => $amount,
            'currency' => $currency,
        ];
    }

    public function verify(array $data): bool
    {
        $orderId = $data['order_id'] ?? $data['cashfree_order_id'] ?? null;

        if (empty($orderId)) {
            return false;
        }

        try {
            $response = $this->client()->get("/orders/{$orderId}");

            if (!$response->successful()) {
                return false;
            }

            $order = $response->json();
            $status = strtoupper((string) ($order['order_status'] ?? ''));

            if ($status !== 'PAID') {
                if (in_array($status, ['EXPIRED', 'TERMINATED', 'FAILED'], true)) {
                    $this->markPaymentFailed($orderId);
                }

                return false;
            }

            $cfPaymentId = $this->fetchSuccessfulPaymentId($orderId);
            $this->markPaymentPaid($orderId, $cfPaymentId);

            return true;
        } catch (Throwable $e) {
            report($e);
            return false;
        }
    }

    protected function fetchSuccessfulPaymentId(string $orderId): ?string
    {
        $response = $this->client()->get("/orders/{$orderId}/payments");

        if (!$response->successful()) {
            return null;
        }

        $payments = $response->json();

        if (!is_array($payments)) {
            return null;
        }

        foreach ($payments as $item) {
            if (strtoupper((string) ($item['payment_status'] ?? '')) === 'SUCCESS') {
                return isset($item['cf_payment_id']) ? (string) $item['cf_payment_id'] : null;
            }
        }

        return null;
    }

    public function refund(
        string $paymentId,
        ?float $amount = null,
        string $currency = 'INR'
    ): array {
        // Cashfree refunds are issued against order_id.
        // Resolve order_id whether caller passes gateway_order_id or gateway_payment_id.
        $payment = Payment::query()
            ->where('gateway', 'cashfree')
            ->where(function ($query) use ($paymentId) {
                $query->where('gateway_order_id', $paymentId)
                    ->orWhere('gateway_payment_id', $paymentId);
            })
            ->first();

        $orderId = $payment?->gateway_order_id ?? $paymentId;
        $refundAmount = $amount !== null
            ? round($amount, 2)
            : ($payment ? round((float) $payment->amount, 2) : null);

        if ($refundAmount === null) {
            throw new Exception('Refund amount is required for Cashfree refunds.');
        }

        $payload = [
            'refund_amount' => $refundAmount,
            'refund_id' => 'refund_' . Str::lower(Str::random(12)),
        ];

        $response = $this->client()->post("/orders/{$orderId}/refunds", $payload);

        if (!$response->successful()) {
            throw new Exception('Cashfree refund failed: ' . $response->body());
        }

        return $response->json();
    }

    public function handleWebhook(string $payload, array $headers = []): bool
    {
        $gateway = $this->gateway();
        $credentials = $gateway->credentials ?? [];
        $secret = $credentials['webhook_secret']
            ?? $credentials['secret_key']
            ?? $credentials['client_secret']
            ?? null;

        if (!$secret) {
            return false;
        }

        $signature = $this->extractHeader($headers, 'x-webhook-signature');
        $timestamp = $this->extractHeader($headers, 'x-webhook-timestamp');

        if (!$signature || !$timestamp) {
            return false;
        }

        $expectedSignature = base64_encode(
            hash_hmac('sha256', $timestamp . $payload, $secret, true)
        );

        if (!hash_equals($expectedSignature, $signature)) {
            return false;
        }

        $event = json_decode($payload, true);
        if (!is_array($event)) {
            return false;
        }

        $eventType = strtoupper((string) ($event['type'] ?? ''));
        $orderId = $event['data']['order']['order_id'] ?? null;
        $cfPaymentId = isset($event['data']['payment']['cf_payment_id'])
            ? (string) $event['data']['payment']['cf_payment_id']
            : null;

        if (!$orderId) {
            return true;
        }

        if ($eventType === 'PAYMENT_SUCCESS_WEBHOOK') {
            $this->markPaymentPaid($orderId, $cfPaymentId);
        } elseif (in_array($eventType, ['PAYMENT_FAILED_WEBHOOK', 'PAYMENT_USER_DROPPED_WEBHOOK'], true)) {
            $this->markPaymentFailed($orderId);
        }

        return true;
    }

    protected function markPaymentPaid(string $orderId, ?string $gatewayPaymentId = null): void
    {
        $shouldDispatchSuccess = false;
        $lockedPayment = null;

        DB::transaction(function () use ($orderId, $gatewayPaymentId, &$shouldDispatchSuccess, &$lockedPayment) {
            $payment = Payment::query()
                ->where('gateway_order_id', $orderId)
                ->lockForUpdate()
                ->first();

            if ($payment && $payment->status !== 'paid') {
                $payment->update([
                    'status' => 'paid',
                    'gateway_payment_id' => $gatewayPaymentId ?? $payment->gateway_payment_id,
                ]);

                $shouldDispatchSuccess = true;
                $lockedPayment = $payment->fresh();
            }
        });

        if ($shouldDispatchSuccess && $lockedPayment) {
            event(new PaymentSucceeded($lockedPayment));
        }
    }

    protected function markPaymentFailed(string $orderId): void
    {
        $shouldDispatchFailed = false;
        $lockedPayment = null;

        DB::transaction(function () use ($orderId, &$shouldDispatchFailed, &$lockedPayment) {
            $payment = Payment::query()
                ->where('gateway_order_id', $orderId)
                ->lockForUpdate()
                ->first();

            if ($payment && $payment->status !== 'paid') {
                $payment->update(['status' => 'failed']);
                $shouldDispatchFailed = true;
                $lockedPayment = $payment->fresh();
            }
        });

        if ($shouldDispatchFailed && $lockedPayment) {
            event(new PaymentFailed($lockedPayment));
        }
    }
}
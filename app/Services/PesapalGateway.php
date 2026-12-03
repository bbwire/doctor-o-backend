<?php

namespace App\Services;

use App\Models\WalletTopUp;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PesapalGateway
{
    public function __construct(
        private readonly HttpFactory $httpFactory
    ) {}

    public function submitOrder(WalletTopUp $topUp): WalletTopUp
    {
        $topUp->loadMissing('user');
        $user = $topUp->user;
        $merchantReference = 'W'.$topUp->id;
        [$firstName, $lastName] = $this->splitName($user?->name ?? 'Patient');

        $payload = [
            'id' => $merchantReference,
            'currency' => (string) config('services.pesapal.currency', 'UGX'),
            'amount' => round((float) $topUp->amount, 2),
            'description' => 'Dr. O wallet top-up',
            'callback_url' => $this->callbackUrl(),
            'notification_id' => $this->ipnId(),
            'billing_address' => [
                'email_address' => $user?->email,
                'phone_number' => $topUp->phone_number,
                'country_code' => 'UG',
                'first_name' => $firstName,
                'middle_name' => '',
                'last_name' => $lastName,
                'line_1' => '',
                'line_2' => '',
                'city' => '',
                'state' => '',
                'postal_code' => '',
                'zip_code' => '',
            ],
        ];

        $response = $this->http()
            ->withToken($this->accessToken())
            ->acceptJson()
            ->post($this->baseUrl().'/Transactions/SubmitOrderRequest', $payload);

        $body = $response->json();
        if (! $response->successful() || ! is_array($body) || empty($body['redirect_url']) || empty($body['order_tracking_id'])) {
            Log::warning('Pesapal order request failed', [
                'topup_id' => $topUp->id,
                'status' => $response->status(),
                'body' => $body,
            ]);
            throw ValidationException::withMessages([
                'provider' => ['Pesapal could not start this payment. Try again shortly.'],
            ]);
        }

        $topUp->provider_reference = (string) $body['order_tracking_id'];
        $meta = $topUp->provider_metadata ?? [];
        $meta['merchant_reference'] = (string) ($body['merchant_reference'] ?? $merchantReference);
        $meta['redirect_url'] = (string) $body['redirect_url'];
        $topUp->provider_metadata = $meta;
        $topUp->save();

        return $topUp;
    }

    /**
     * @return array<string, mixed>
     */
    public function transactionStatus(string $orderTrackingId): array
    {
        $response = $this->http()
            ->withToken($this->accessToken())
            ->acceptJson()
            ->get($this->baseUrl().'/Transactions/GetTransactionStatus', [
                'orderTrackingId' => $orderTrackingId,
            ]);

        $body = $response->json();
        if (! $response->successful() || ! is_array($body)) {
            Log::warning('Pesapal status request failed', [
                'order_tracking_id' => $orderTrackingId,
                'status' => $response->status(),
            ]);

            return [];
        }

        return $body;
    }

    protected function accessToken(): string
    {
        $token = Cache::get('pesapal.access_token');
        if (is_string($token) && $token !== '') {
            return $token;
        }

        $key = (string) config('services.pesapal.consumer_key');
        $secret = (string) config('services.pesapal.consumer_secret');
        if ($key === '' || $secret === '') {
            throw ValidationException::withMessages([
                'provider' => ['Pesapal is not configured.'],
            ]);
        }

        $response = $this->http()
            ->acceptJson()
            ->post($this->baseUrl().'/Auth/RequestToken', [
                'consumer_key' => $key,
                'consumer_secret' => $secret,
            ]);

        $issued = $response->json('token');
        if (! $response->successful() || ! is_string($issued) || $issued === '') {
            Log::warning('Pesapal token request failed', ['status' => $response->status()]);
            throw ValidationException::withMessages([
                'provider' => ['Pesapal could not start this payment. Try again shortly.'],
            ]);
        }

        Cache::put('pesapal.access_token', $issued, now()->addMinutes(4));

        return $issued;
    }

    protected function ipnId(): string
    {
        $configured = (string) config('services.pesapal.ipn_id');
        if ($configured !== '') {
            return $configured;
        }

        $url = $this->ipnUrl();
        $cacheKey = 'pesapal.ipn_id.'.md5($url);

        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $response = $this->http()
            ->withToken($this->accessToken())
            ->acceptJson()
            ->post($this->baseUrl().'/URLSetup/RegisterIPN', [
                'url' => $url,
                'ipn_notification_type' => 'GET',
            ]);

        $ipnId = $response->json('ipn_id');
        if (! $response->successful() || ! is_string($ipnId) || $ipnId === '') {
            Log::warning('Pesapal IPN registration failed', ['status' => $response->status(), 'url' => $url]);
            throw ValidationException::withMessages([
                'provider' => ['Pesapal could not start this payment. Try again shortly.'],
            ]);
        }

        Cache::forever($cacheKey, $ipnId);

        return $ipnId;
    }

    protected function baseUrl(): string
    {
        return rtrim((string) config('services.pesapal.base_url'), '/');
    }

    protected function callbackUrl(): string
    {
        $configured = (string) config('services.pesapal.callback_url');
        if ($configured !== '') {
            return $configured;
        }

        return rtrim((string) config('app.frontend_url'), '/').'/wallet';
    }

    protected function ipnUrl(): string
    {
        $configured = (string) config('services.pesapal.ipn_url');
        if ($configured !== '') {
            return $configured;
        }

        return rtrim((string) config('app.url'), '/').'/api/v1/payments/pesapal/ipn';
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = $parts[0] ?? 'Patient';
        $last = count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : $first;

        return [$first, $last];
    }

    protected function http(): HttpFactory
    {
        return $this->httpFactory;
    }
}

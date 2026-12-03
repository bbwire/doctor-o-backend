<?php

namespace App\Services;

use App\Models\User;
use App\Models\WalletTopUp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class MobileMoneyService
{
    public function __construct(
        private readonly WalletService $walletService,
        private readonly MtnMomoGateway $mtnGateway,
        private readonly AirtelMoneyGateway $airtelGateway,
        private readonly PesapalGateway $pesapalGateway,
    ) {}

    public function initiateWalletTopUp(User $user, float $amount, string $phoneNumber, string $provider): WalletTopUp
    {
        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => ['Top-up amount must be greater than zero.'],
            ]);
        }

        $provider = $this->normaliseProvider($provider);
        if (! in_array($provider, ['mtn_momo', 'airtel_money', 'pesapal'], true)) {
            throw ValidationException::withMessages([
                'provider' => ['Unsupported provider.'],
            ]);
        }

        $phoneNumber = trim($phoneNumber);
        if ($phoneNumber === '') {
            $phoneNumber = trim((string) ($user->phone ?? ''));
        }
        if ($phoneNumber === '') {
            throw ValidationException::withMessages([
                'phone_number' => ['A phone number is required for this payment.'],
            ]);
        }

        $currency = $provider === 'pesapal'
            ? (string) config('services.pesapal.currency', 'UGX')
            : 'UGX';

        /** @var WalletTopUp $topUp */
        $topUp = WalletTopUp::create([
            'user_id' => $user->id,
            'amount' => $amount,
            'currency' => $currency,
            'provider' => $provider,
            'phone_number' => $phoneNumber,
            'status' => 'pending',
        ]);

        if ($provider === 'mtn_momo') {
            $this->mtnGateway->initiateCollection($topUp);
        } elseif ($provider === 'airtel_money') {
            $this->airtelGateway->initiateCollection($topUp);
        } else {
            $this->pesapalGateway->submitOrder($topUp);
        }

        return $topUp->fresh();
    }

    public function handleMtnCallback(array $payload): void
    {
        $referenceId = $payload['referenceId'] ?? $payload['refId'] ?? null;
        if (! is_string($referenceId) || $referenceId === '') {
            return;
        }

        /** @var WalletTopUp|null $topUp */
        $topUp = WalletTopUp::query()
            ->where('provider', 'mtn_momo')
            ->where('provider_reference', $referenceId)
            ->first();

        if (! $topUp) {
            return;
        }

        $status = strtolower((string) ($payload['status'] ?? ''));
        if ($status === '') {
            return;
        }

        $this->finaliseTopUp($topUp, $status === 'success' || $status === 'successful');
    }

    public function handleAirtelCallback(array $payload): void
    {
        $reference = $payload['data']['reference'] ?? $payload['reference'] ?? null;
        if (! is_string($reference) || $reference === '') {
            return;
        }

        /** @var WalletTopUp|null $topUp */
        $topUp = WalletTopUp::query()
            ->where('provider', 'airtel_money')
            ->where('provider_reference', $reference)
            ->first();

        if (! $topUp) {
            return;
        }

        $status = strtolower((string) ($payload['status'] ?? $payload['data']['status'] ?? ''));
        if ($status === '') {
            return;
        }

        $this->finaliseTopUp($topUp, $status === 'success' || $status === 'successful');
    }

    public function refreshTopUp(WalletTopUp $topUp): WalletTopUp
    {
        if ($topUp->provider !== 'pesapal' || $topUp->status !== 'pending') {
            return $topUp;
        }

        $trackingId = (string) ($topUp->provider_reference ?? '');
        if ($trackingId === '') {
            return $topUp;
        }

        $this->applyPesapalStatus($topUp, $this->pesapalGateway->transactionStatus($trackingId));

        return $topUp->fresh() ?? $topUp;
    }

    public function handlePesapalIpn(string $orderTrackingId, ?string $merchantReference = null): void
    {
        if ($orderTrackingId === '') {
            return;
        }

        $topUp = WalletTopUp::query()
            ->where('provider', 'pesapal')
            ->where('provider_reference', $orderTrackingId)
            ->first();

        if (! $topUp) {
            Log::info('Pesapal IPN did not match a top-up', [
                'order_tracking_id' => $orderTrackingId,
                'merchant_reference' => $merchantReference,
            ]);

            return;
        }

        $this->applyPesapalStatus($topUp, $this->pesapalGateway->transactionStatus($orderTrackingId));
    }

    /**
     * @param  array<string, mixed>  $status
     */
    protected function applyPesapalStatus(WalletTopUp $topUp, array $status): void
    {
        if ($status === []) {
            return;
        }

        $meta = $topUp->provider_metadata ?? [];
        $meta['last_status'] = $status;
        $topUp->provider_metadata = $meta;
        $topUp->save();

        $description = strtoupper((string) ($status['payment_status_description'] ?? ''));
        $statusCode = isset($status['status_code']) ? (int) $status['status_code'] : null;
        $completed = $statusCode === 1 || $description === 'COMPLETED';
        $failed = in_array($statusCode, [2, 3], true) || in_array($description, ['FAILED', 'REVERSED'], true);

        if (! $completed && ! $failed) {
            return;
        }

        if ($completed && ! $this->pesapalPaymentMatches($topUp, $status)) {
            Log::error('Pesapal payment did not match the wallet top-up', [
                'topup_id' => $topUp->id,
                'expected_amount' => (float) $topUp->amount,
                'reported_amount' => $status['amount'] ?? null,
                'expected_reference' => $topUp->provider_metadata['merchant_reference'] ?? null,
                'reported_reference' => $status['merchant_reference'] ?? null,
            ]);

            return;
        }

        $this->finaliseTopUp($topUp, $completed);
    }

    /**
     * @param  array<string, mixed>  $status
     */
    protected function pesapalPaymentMatches(WalletTopUp $topUp, array $status): bool
    {
        $expectedReference = (string) ($topUp->provider_metadata['merchant_reference'] ?? '');
        $reportedReference = (string) ($status['merchant_reference'] ?? '');
        if ($expectedReference !== '' && $reportedReference !== '' && $expectedReference !== $reportedReference) {
            return false;
        }

        $currency = strtoupper((string) ($status['currency'] ?? $topUp->currency));
        if ($currency !== strtoupper((string) $topUp->currency)) {
            return false;
        }

        if (! isset($status['amount'])) {
            return false;
        }

        return abs(((float) $status['amount']) - ((float) $topUp->amount)) < 0.01;
    }

    protected function finaliseTopUp(WalletTopUp $topUp, bool $successful): void
    {
        if ($topUp->status === 'successful') {
            return;
        }

        DB::transaction(function () use ($topUp, $successful): void {
            $topUp->refresh();
            if ($topUp->status === 'successful') {
                return;
            }

            if (! $successful) {
                $topUp->status = 'failed';
                $topUp->save();

                return;
            }

            $user = $topUp->user()->lockForUpdate()->firstOrFail();

            $transaction = $this->walletService->topUp($user, (float) $topUp->amount);

            $meta = $transaction->meta ?? [];
            $meta['wallet_topup_id'] = $topUp->id;
            $transaction->meta = $meta;
            $transaction->save();

            $topUp->status = 'successful';
            $topUp->save();
        });
    }

    protected function normaliseProvider(string $provider): string
    {
        $provider = strtolower($provider);
        if (in_array($provider, ['mtn', 'mtn_momo', 'mtn-momo'], true)) {
            return 'mtn_momo';
        }
        if (in_array($provider, ['airtel', 'airtel_money', 'airtel-money'], true)) {
            return 'airtel_money';
        }
        if (in_array($provider, ['pesapal', 'pesa_pal', 'card'], true)) {
            return 'pesapal';
        }

        return $provider;
    }
}

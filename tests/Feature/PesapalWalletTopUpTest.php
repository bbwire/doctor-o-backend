<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WalletTopUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PesapalWalletTopUpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'services.pesapal.base_url' => 'https://cybqa.pesapal.com/pesapalv3/api',
            'services.pesapal.consumer_key' => 'test-key',
            'services.pesapal.consumer_secret' => 'test-secret',
            'services.pesapal.ipn_id' => 'ipn-test',
            'services.pesapal.callback_url' => 'https://dro.ug/wallet',
            'services.pesapal.currency' => 'UGX',
        ]);
    }

    public function test_patient_is_sent_to_pesapal_checkout(): void
    {
        $patient = User::factory()->patient()->create([
            'phone' => '256700000001',
        ]);

        Http::fake(function ($request) {
            if (str_contains($request->url(), 'Auth/RequestToken')) {
                return Http::response(['token' => 'tok', 'status' => '200']);
            }

            if (str_contains($request->url(), 'Transactions/SubmitOrderRequest')) {
                return Http::response([
                    'order_tracking_id' => 'track-1',
                    'merchant_reference' => $request['id'],
                    'redirect_url' => 'https://pay.pesapal.com/iframe/test',
                    'status' => '200',
                ]);
            }

            return Http::response([], 404);
        });

        Sanctum::actingAs($patient);

        $response = $this->postJson('/api/v1/wallet/top-up/initiate', [
            'amount' => 5000,
            'provider' => 'pesapal',
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('data.provider', 'pesapal')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.redirect_url', 'https://pay.pesapal.com/iframe/test');

        $this->assertDatabaseHas('wallet_topups', [
            'user_id' => $patient->id,
            'provider' => 'pesapal',
            'provider_reference' => 'track-1',
            'status' => 'pending',
            'phone_number' => '256700000001',
        ]);
    }

    public function test_pesapal_ipn_credits_the_wallet_once(): void
    {
        $patient = User::factory()->patient()->create(['wallet_balance' => 0]);
        $topUp = WalletTopUp::create([
            'user_id' => $patient->id,
            'amount' => 5000,
            'currency' => 'UGX',
            'provider' => 'pesapal',
            'phone_number' => '256700000001',
            'status' => 'pending',
            'provider_reference' => 'track-1',
            'provider_metadata' => ['merchant_reference' => 'W1'],
        ]);
        $topUp->provider_metadata = ['merchant_reference' => 'W'.$topUp->id];
        $topUp->save();

        Http::fake([
            'https://cybqa.pesapal.com/pesapalv3/api/Auth/RequestToken' => Http::response(['token' => 'tok', 'status' => '200']),
            'https://cybqa.pesapal.com/pesapalv3/api/Transactions/GetTransactionStatus*' => Http::response([
                'payment_status_description' => 'COMPLETED',
                'status_code' => 1,
                'amount' => 5000,
                'currency' => 'UGX',
                'merchant_reference' => 'W'.$topUp->id,
            ]),
        ]);

        $this->getJson('/api/v1/payments/pesapal/ipn?OrderTrackingId=track-1&OrderMerchantReference=W'.$topUp->id)
            ->assertOk()
            ->assertJsonPath('status', 200);

        $this->getJson('/api/v1/payments/pesapal/ipn?OrderTrackingId=track-1&OrderMerchantReference=W'.$topUp->id)
            ->assertOk();

        $this->assertSame('successful', $topUp->fresh()->status);
        $this->assertEquals(5000, (float) $patient->fresh()->wallet_balance);
    }

    public function test_pesapal_does_not_credit_a_failed_or_mismatched_payment(): void
    {
        $patient = User::factory()->patient()->create(['wallet_balance' => 1000]);
        $failed = WalletTopUp::create([
            'user_id' => $patient->id,
            'amount' => 5000,
            'currency' => 'UGX',
            'provider' => 'pesapal',
            'phone_number' => '256700000001',
            'status' => 'pending',
            'provider_reference' => 'track-failed',
            'provider_metadata' => ['merchant_reference' => 'W-failed'],
        ]);
        $mismatch = WalletTopUp::create([
            'user_id' => $patient->id,
            'amount' => 8000,
            'currency' => 'UGX',
            'provider' => 'pesapal',
            'phone_number' => '256700000001',
            'status' => 'pending',
            'provider_reference' => 'track-mismatch',
            'provider_metadata' => ['merchant_reference' => 'W-mismatch'],
        ]);

        Http::fake(function ($request) use ($failed, $mismatch) {
            if (str_contains($request->url(), 'Auth/RequestToken')) {
                return Http::response(['token' => 'tok', 'status' => '200']);
            }

            $trackingId = $request->data()['orderTrackingId'] ?? null;
            if ($trackingId === $failed->provider_reference) {
                return Http::response([
                    'payment_status_description' => 'FAILED',
                    'status_code' => 2,
                    'amount' => 5000,
                    'currency' => 'UGX',
                    'merchant_reference' => 'W-failed',
                ]);
            }

            if ($trackingId === $mismatch->provider_reference) {
                return Http::response([
                    'payment_status_description' => 'COMPLETED',
                    'status_code' => 1,
                    'amount' => 1000,
                    'currency' => 'UGX',
                    'merchant_reference' => 'W-mismatch',
                ]);
            }

            return Http::response([], 404);
        });

        $this->getJson('/api/v1/payments/pesapal/ipn?OrderTrackingId=track-failed')->assertOk();
        $this->getJson('/api/v1/payments/pesapal/ipn?OrderTrackingId=track-mismatch')->assertOk();

        $this->assertSame('failed', $failed->fresh()->status);
        $this->assertSame('pending', $mismatch->fresh()->status);
        $this->assertEquals(1000, (float) $patient->fresh()->wallet_balance);
    }
}

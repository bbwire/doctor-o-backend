<?php

namespace Tests\Feature;

use App\Models\BankTransactionMatch;
use App\Models\User;
use App\Models\WalletTopUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BankReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_accountant_balances_pesapal_receipts_against_manual_bank_figures(): void
    {
        $accountant = User::factory()->accountant()->create();
        $patient = User::factory()->patient()->create();
        $receipt = $this->topUp($patient, 10000, 'pesapal', 'successful', 'track-100');
        $this->topUp($patient, 4000, 'pesapal', 'pending', 'track-pending');
        $this->topUp($patient, 7000, 'mtn_momo', 'successful', 'mtn-1');

        Sanctum::actingAs($accountant);

        $this->getJson('/api/v1/admin/finance/reconciliation?from=2026-12-01&to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.summary.pesapal_total', 10000)
            ->assertJsonPath('data.summary.pesapal_count', 1)
            ->assertJsonPath('data.summary.difference', 10000)
            ->assertJsonPath('data.summary.unmatched_pesapal_count', 1);

        $created = $this->postJson('/api/v1/admin/finance/bank-transactions', [
            'transacted_on' => '2026-12-04',
            'amount' => 10000,
            'description' => 'Pesapal settlement',
            'reference' => 'BNK-44',
        ])->assertCreated();

        $bankId = $created->json('data.id');

        $this->postJson("/api/v1/admin/finance/bank-transactions/{$bankId}/match", [
            'wallet_topup_id' => $receipt->id,
        ])->assertOk();

        $this->getJson('/api/v1/admin/finance/reconciliation?from=2026-12-01&to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('data.summary.bank_total', 10000)
            ->assertJsonPath('data.summary.difference', 0)
            ->assertJsonPath('data.summary.unmatched_pesapal_count', 0)
            ->assertJsonPath('data.summary.unmatched_bank_count', 0);

        $this->assertDatabaseHas('bank_transaction_matches', [
            'bank_transaction_id' => $bankId,
            'wallet_topup_id' => $receipt->id,
        ]);
    }

    public function test_a_receipt_cannot_be_matched_twice_and_removing_the_deposit_clears_it(): void
    {
        $accountant = User::factory()->accountant()->create();
        $patient = User::factory()->patient()->create();
        $receipt = $this->topUp($patient, 5000, 'pesapal', 'successful', 'track-5');
        $pending = $this->topUp($patient, 5000, 'pesapal', 'pending', 'track-6');

        Sanctum::actingAs($accountant);

        $first = $this->postJson('/api/v1/admin/finance/bank-transactions', [
            'transacted_on' => '2026-12-02',
            'amount' => 5000,
            'description' => 'First deposit',
        ])->assertCreated()->json('data.id');

        $second = $this->postJson('/api/v1/admin/finance/bank-transactions', [
            'transacted_on' => '2026-12-03',
            'amount' => 5000,
            'description' => 'Second deposit',
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/admin/finance/bank-transactions/{$first}/match", [
            'wallet_topup_id' => $pending->id,
        ])->assertStatus(422);

        $this->postJson("/api/v1/admin/finance/bank-transactions/{$first}/match", [
            'wallet_topup_id' => $receipt->id,
        ])->assertOk();

        $this->postJson("/api/v1/admin/finance/bank-transactions/{$second}/match", [
            'wallet_topup_id' => $receipt->id,
        ])->assertStatus(422);

        $this->deleteJson("/api/v1/admin/finance/bank-transactions/{$first}")
            ->assertOk();

        $this->assertSame(0, BankTransactionMatch::query()->count());
    }

    public function test_receptionist_cannot_open_reconciliation(): void
    {
        $receptionist = User::factory()->receptionist()->create();
        Sanctum::actingAs($receptionist);

        $this->getJson('/api/v1/admin/finance/reconciliation?from=2026-12-01&to=2026-12-31')
            ->assertForbidden();
    }

    private function topUp(User $patient, float $amount, string $provider, string $status, string $reference): WalletTopUp
    {
        return WalletTopUp::create([
            'user_id' => $patient->id,
            'amount' => $amount,
            'currency' => 'UGX',
            'provider' => $provider,
            'phone_number' => '256700000001',
            'status' => $status,
            'provider_reference' => $reference,
        ]);
    }
}

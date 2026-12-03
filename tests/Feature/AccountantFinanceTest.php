<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\PayoutRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountantFinanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_accountant_can_oversee_finance_and_approve_a_doctor_payout(): void
    {
        $accountant = User::factory()->accountant()->create();
        $doctor = User::factory()->doctor()->create(['doctor_wallet_balance' => 80000]);
        $payout = PayoutRequest::create([
            'user_id' => $doctor->id,
            'amount' => 25000,
            'status' => 'pending',
            'requested_at' => now(),
        ]);

        Sanctum::actingAs($accountant);

        $this->getJson('/api/v1/admin/users')->assertForbidden();
        $this->getJson('/api/v1/admin/finance')
            ->assertOk()
            ->assertJsonPath('data.summary.pending_payout_count', 1);

        $this->postJson("/api/v1/admin/finance/payout-requests/{$payout->id}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertSame('approved', $payout->fresh()->status);
        $this->assertEquals(55000, (float) $doctor->fresh()->doctor_wallet_balance);
        $this->assertTrue(
            Notification::query()->where('user_id', $doctor->id)->where('type', 'payout_approved')->exists()
        );

        $this->postJson("/api/v1/admin/finance/payout-requests/{$payout->id}/approve")
            ->assertStatus(422);
    }

    public function test_accountant_can_decline_a_payout_without_touching_the_balance(): void
    {
        $accountant = User::factory()->accountant()->create();
        $doctor = User::factory()->doctor()->create(['doctor_wallet_balance' => 40000]);
        $payout = PayoutRequest::create([
            'user_id' => $doctor->id,
            'amount' => 10000,
            'status' => 'pending',
            'requested_at' => now(),
        ]);

        Sanctum::actingAs($accountant);

        $this->postJson("/api/v1/admin/finance/payout-requests/{$payout->id}/reject", [
            'notes' => 'Bank details are missing.',
        ])->assertOk()->assertJsonPath('data.status', 'rejected');

        $this->assertSame('rejected', $payout->fresh()->status);
        $this->assertEquals(40000, (float) $doctor->fresh()->doctor_wallet_balance);
    }

    public function test_receptionist_still_cannot_open_finance(): void
    {
        Sanctum::actingAs(User::factory()->receptionist()->create());

        $this->getJson('/api/v1/admin/finance/payout-requests')->assertForbidden();
    }
}

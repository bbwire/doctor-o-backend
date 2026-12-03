<?php

namespace Tests\Feature;

use App\Models\Consultation;
use App\Models\HealthcareProfessional;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReceptionDeskApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_receptionist_can_view_waiting_room_patients_and_doctor_contacts(): void
    {
        $receptionist = User::factory()->receptionist()->create();
        $patient = User::factory()->patient()->create([
            'name' => 'Amina Kato',
            'phone' => '0700000001',
        ]);
        $doctor = User::factory()->doctor()->create([
            'name' => 'Dr. Okello',
            'phone' => '0700000002',
        ]);
        HealthcareProfessional::factory()->create([
            'user_id' => $doctor->id,
            'speciality' => 'General Doctor',
        ]);
        Consultation::factory()->create([
            'patient_id' => $patient->id,
            'doctor_id' => null,
            'status' => 'waiting',
            'metadata' => ['requested_category' => 'General Doctor'],
        ]);

        Sanctum::actingAs($receptionist);

        $this->getJson('/api/v1/admin/waiting-room')
            ->assertOk()
            ->assertJsonPath('data.0.patient.name', 'Amina Kato')
            ->assertJsonPath('data.0.patient.phone', '0700000001')
            ->assertJsonPath('data.0.status', 'waiting');

        $this->getJson('/api/v1/admin/patients')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Amina Kato')
            ->assertJsonPath('data.0.patient_number', $patient->patient_number);

        $this->getJson('/api/v1/admin/doctors')
            ->assertOk()
            ->assertJsonPath('data.0.user.name', 'Dr. Okello')
            ->assertJsonPath('data.0.user.phone', '0700000002')
            ->assertJsonPath('data.0.user.email', $doctor->email);
    }

    public function test_receptionist_can_book_a_patient_into_the_waiting_room(): void
    {
        $receptionist = User::factory()->receptionist()->create();
        $patient = User::factory()->patient()->create();

        Sanctum::actingAs($receptionist);

        $response = $this->postJson('/api/v1/admin/bookings', [
            'patient_id' => $patient->id,
            'category' => 'General Doctor',
            'scheduled_at' => now()->addDay()->toISOString(),
            'consultation_type' => 'video',
            'reason' => 'Walk-in fever',
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('data.status', 'waiting')
            ->assertJsonPath('data.doctor_id', null)
            ->assertJsonPath('data.patient_id', $patient->id);

        $this->assertDatabaseHas('consultations', [
            'id' => $response->json('data.id'),
            'status' => 'waiting',
            'doctor_id' => null,
        ]);
    }

    public function test_receptionist_can_link_a_waiting_patient_to_a_doctor(): void
    {
        $receptionist = User::factory()->receptionist()->create();
        $patient = User::factory()->patient()->create(['wallet_balance' => 20000]);
        $doctor = User::factory()->doctor()->create(['name' => 'Dr. Namu']);
        HealthcareProfessional::factory()->create([
            'user_id' => $doctor->id,
            'speciality' => 'General Doctor',
            'consultation_charge' => 5000,
            'is_active' => true,
            'is_approved' => true,
        ]);
        $consultation = Consultation::factory()->create([
            'patient_id' => $patient->id,
            'doctor_id' => null,
            'status' => 'waiting',
            'scheduled_at' => now()->addDays(2)->setTime(10, 0),
            'metadata' => ['requested_category' => 'General Doctor'],
        ]);

        Sanctum::actingAs($receptionist);

        $this->postJson("/api/v1/admin/consultations/{$consultation->id}/assign-doctor", [
            'doctor_id' => $doctor->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'scheduled')
            ->assertJsonPath('data.doctor_id', $doctor->id);

        $this->assertDatabaseHas('consultations', [
            'id' => $consultation->id,
            'status' => 'scheduled',
            'doctor_id' => $doctor->id,
        ]);
        $this->assertEquals(15000, (float) $patient->fresh()->wallet_balance);
    }

    public function test_receptionist_cannot_use_full_admin_routes(): void
    {
        $receptionist = User::factory()->receptionist()->create();

        Sanctum::actingAs($receptionist);

        $this->getJson('/api/v1/admin/users')->assertForbidden();
        $this->getJson('/api/v1/admin/institutions')->assertForbidden();
        $this->getJson('/api/v1/admin/finance')->assertForbidden();
        $this->getJson('/api/v1/admin/consultations')->assertForbidden();
    }

    public function test_receptionist_can_text_a_patient_and_the_patient_can_reply(): void
    {
        $receptionist = User::factory()->receptionist()->create();
        $patient = User::factory()->patient()->create();
        $consultation = Consultation::factory()->create([
            'patient_id' => $patient->id,
            'status' => 'waiting',
            'doctor_id' => null,
        ]);

        Sanctum::actingAs($receptionist);

        $this->postJson("/api/v1/admin/consultations/{$consultation->id}/messages", [
            'text' => 'Please come to the front desk.',
        ])->assertCreated()
            ->assertJsonPath('data.sender', 'reception')
            ->assertJsonPath('data.text', 'Please come to the front desk.');

        $this->assertDatabaseHas('notifications', [
            'user_id' => $patient->id,
            'type' => 'consultation_message',
        ]);

        $this->getJson("/api/v1/admin/patients/{$patient->id}/consultations")
            ->assertOk()
            ->assertJsonPath('data.0.id', $consultation->id);

        Sanctum::actingAs($patient);

        $this->getJson("/api/v1/consultations/{$consultation->id}/messages")
            ->assertOk()
            ->assertJsonPath('data.0.sender', 'reception')
            ->assertJsonPath('data.0.text', 'Please come to the front desk.');

        $this->postJson("/api/v1/consultations/{$consultation->id}/messages", [
            'text' => 'I am on my way.',
        ])->assertCreated()
            ->assertJsonPath('data.sender', 'patient');

        Sanctum::actingAs($receptionist);

        $this->getJson("/api/v1/admin/consultations/{$consultation->id}/messages")
            ->assertOk()
            ->assertJsonPath('data.1.text', 'I am on my way.');
    }

    public function test_patient_cannot_use_the_reception_desk(): void
    {
        $patient = User::factory()->patient()->create();

        Sanctum::actingAs($patient);

        $this->getJson('/api/v1/admin/waiting-room')
            ->assertForbidden()
            ->assertJsonPath('message', 'Forbidden. Admin access required.');
    }
}

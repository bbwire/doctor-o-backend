<?php

namespace Tests\Feature;

use App\Models\Consultation;
use App\Models\ConsultationWebrtcSignal;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ConsultationWebrtcSignalTest extends TestCase
{
    use RefreshDatabase;

    public function test_doctor_and_patient_exchange_each_others_signals_only(): void
    {
        $consultation = Consultation::factory()->create([
            'consultation_type' => 'video',
            'status' => 'scheduled',
        ]);

        Sanctum::actingAs($consultation->doctor);
        $this->postJson("/api/v1/doctor/consultations/{$consultation->id}/webrtc-signals", [
            'type' => 'ready',
            'payload' => ['sessionId' => 'doctor-session'],
        ])->assertCreated()
            ->assertJsonPath('data.type', 'ready');

        Sanctum::actingAs($consultation->patient);
        $this->postJson("/api/v1/consultations/{$consultation->id}/webrtc-signals", [
            'type' => 'ready',
            'payload' => ['sessionId' => 'patient-session'],
        ])->assertCreated();

        Sanctum::actingAs($consultation->doctor);
        $this->getJson("/api/v1/doctor/consultations/{$consultation->id}/webrtc-signals")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'ready')
            ->assertJsonPath('data.0.payload.sessionId', 'patient-session');

        Sanctum::actingAs($consultation->patient);
        $this->getJson("/api/v1/consultations/{$consultation->id}/webrtc-signals")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.payload.sessionId', 'doctor-session');
    }

    public function test_poll_still_returns_latest_offer_when_cursor_is_past_it(): void
    {
        $consultation = Consultation::factory()->create([
            'consultation_type' => 'video',
            'status' => 'scheduled',
        ]);

        Sanctum::actingAs($consultation->doctor);
        $this->postJson("/api/v1/doctor/consultations/{$consultation->id}/webrtc-signals", [
            'type' => 'ready',
            'payload' => ['sessionId' => 'doctor-session'],
        ])->assertCreated();
        $this->postJson("/api/v1/doctor/consultations/{$consultation->id}/webrtc-signals", [
            'type' => 'offer',
            'payload' => [
                'type' => 'offer',
                'sdp' => 'v=0',
                'sessionId' => 'doctor-session',
                'forSession' => 'patient-session',
            ],
        ])->assertCreated();

        $latestId = ConsultationWebrtcSignal::query()->max('id');

        Sanctum::actingAs($consultation->patient);
        $this->getJson("/api/v1/consultations/{$consultation->id}/webrtc-signals?after_id={$latestId}")
            ->assertOk()
            ->assertJsonFragment(['type' => 'ready'])
            ->assertJsonFragment([
                'type' => 'offer',
                'payload' => [
                    'type' => 'offer',
                    'sdp' => 'v=0',
                    'sessionId' => 'doctor-session',
                    'forSession' => 'patient-session',
                ],
            ]);
    }

    public function test_ready_replaces_that_peers_previous_signals_and_keeps_the_other_peer(): void
    {
        $consultation = Consultation::factory()->create([
            'consultation_type' => 'video',
            'status' => 'scheduled',
        ]);

        Sanctum::actingAs($consultation->patient);
        $this->postJson("/api/v1/consultations/{$consultation->id}/webrtc-signals", [
            'type' => 'ready',
            'payload' => ['sessionId' => 'patient-session'],
        ])->assertCreated();

        Sanctum::actingAs($consultation->doctor);
        $this->postJson("/api/v1/doctor/consultations/{$consultation->id}/webrtc-signals", [
            'type' => 'offer',
            'payload' => [
                'type' => 'offer',
                'sdp' => 'v=0-old',
                'sessionId' => 'doctor-session',
                'forSession' => 'patient-session',
            ],
        ])->assertCreated();

        $this->postJson("/api/v1/doctor/consultations/{$consultation->id}/webrtc-signals", [
            'type' => 'ready',
            'payload' => ['sessionId' => 'doctor-session-2'],
        ])->assertCreated();

        $this->assertDatabaseMissing('consultation_webrtc_signals', [
            'consultation_id' => $consultation->id,
            'type' => 'offer',
        ]);
        $this->assertDatabaseHas('consultation_webrtc_signals', [
            'consultation_id' => $consultation->id,
            'sender' => 'patient',
            'type' => 'ready',
        ]);
        $this->assertSame(1, ConsultationWebrtcSignal::query()->where('sender', 'doctor')->count());
    }

    public function test_a_new_offer_drops_previous_candidates_from_that_peer(): void
    {
        $consultation = Consultation::factory()->create([
            'consultation_type' => 'audio',
            'status' => 'scheduled',
        ]);

        Sanctum::actingAs($consultation->doctor);
        $this->postJson("/api/v1/doctor/consultations/{$consultation->id}/webrtc-signals", [
            'type' => 'offer',
            'payload' => [
                'type' => 'offer',
                'sdp' => 'v=0-old',
                'sessionId' => 'doctor-session',
                'forSession' => 'patient-session',
            ],
        ])->assertCreated();

        $this->postJson("/api/v1/doctor/consultations/{$consultation->id}/webrtc-signals", [
            'type' => 'ice-candidate',
            'payload' => [
                'candidate' => 'candidate:1 1 UDP 1 127.0.0.1 9 typ host',
                'sessionId' => 'doctor-session',
            ],
        ])->assertCreated();

        $this->postJson("/api/v1/doctor/consultations/{$consultation->id}/webrtc-signals", [
            'type' => 'offer',
            'payload' => [
                'type' => 'offer',
                'sdp' => 'v=0-new',
                'sessionId' => 'doctor-session',
                'forSession' => 'patient-session',
            ],
        ])->assertCreated();

        $this->assertDatabaseMissing('consultation_webrtc_signals', ['type' => 'ice-candidate']);
        $this->assertSame(1, ConsultationWebrtcSignal::query()->where('type', 'offer')->count());
        $this->assertSame('v=0-new', ConsultationWebrtcSignal::query()->first()->payload['sdp']);
    }

    public function test_a_delayed_leave_does_not_erase_the_new_session(): void
    {
        $consultation = Consultation::factory()->create([
            'consultation_type' => 'video',
            'status' => 'scheduled',
        ]);

        Sanctum::actingAs($consultation->doctor);
        $this->postJson("/api/v1/doctor/consultations/{$consultation->id}/webrtc-signals", [
            'type' => 'ready',
            'payload' => ['sessionId' => 'doctor-session-2'],
        ])->assertCreated();

        $this->postJson("/api/v1/doctor/consultations/{$consultation->id}/webrtc-signals", [
            'type' => 'leave',
            'payload' => ['sessionId' => 'doctor-session-1'],
        ])->assertCreated();

        $this->assertDatabaseMissing('consultation_webrtc_signals', [
            'consultation_id' => $consultation->id,
            'type' => 'leave',
        ]);
        $this->assertDatabaseHas('consultation_webrtc_signals', [
            'consultation_id' => $consultation->id,
            'sender' => 'doctor',
            'type' => 'ready',
        ]);

        $this->postJson("/api/v1/doctor/consultations/{$consultation->id}/webrtc-signals", [
            'type' => 'leave',
            'payload' => ['sessionId' => 'doctor-session-2'],
        ])->assertCreated();

        $this->assertDatabaseHas('consultation_webrtc_signals', [
            'consultation_id' => $consultation->id,
            'type' => 'leave',
        ]);
        $this->assertDatabaseMissing('consultation_webrtc_signals', [
            'consultation_id' => $consultation->id,
            'type' => 'ready',
        ]);
    }

    public function test_ice_candidate_keeps_the_media_line(): void
    {
        $consultation = Consultation::factory()->create([
            'consultation_type' => 'video',
            'status' => 'scheduled',
        ]);

        Sanctum::actingAs($consultation->patient);
        $this->postJson("/api/v1/consultations/{$consultation->id}/webrtc-signals", [
            'type' => 'ice-candidate',
            'payload' => [
                'candidate' => 'candidate:1 1 udp 2122260223 10.0.0.8 58485 typ host',
                'sdpMid' => '0',
                'sdpMLineIndex' => 1,
                'usernameFragment' => 'LYUQ',
                'sessionId' => 'patient-session',
            ],
        ])->assertCreated();

        $stored = ConsultationWebrtcSignal::query()->first();
        $this->assertSame('0', $stored->payload['sdpMid']);
        $this->assertSame(1, $stored->payload['sdpMLineIndex']);
        $this->assertSame('LYUQ', $stored->payload['usernameFragment']);

        Sanctum::actingAs($consultation->doctor);
        $this->getJson("/api/v1/doctor/consultations/{$consultation->id}/webrtc-signals")
            ->assertOk()
            ->assertJsonPath('data.0.payload.sdpMid', '0')
            ->assertJsonPath('data.0.payload.sdpMLineIndex', 1);
    }

    public function test_empty_ice_candidate_is_ignored(): void
    {
        $consultation = Consultation::factory()->create([
            'consultation_type' => 'video',
            'status' => 'scheduled',
        ]);

        Sanctum::actingAs($consultation->doctor);
        $this->postJson("/api/v1/doctor/consultations/{$consultation->id}/webrtc-signals", [
            'type' => 'ice-candidate',
            'payload' => [
                'candidate' => '',
                'sdpMid' => null,
                'sdpMLineIndex' => null,
                'sessionId' => 'doctor-session',
            ],
        ])->assertCreated();

        $this->assertDatabaseMissing('consultation_webrtc_signals', [
            'consultation_id' => $consultation->id,
            'type' => 'ice-candidate',
        ]);
    }

    public function test_outsider_cannot_signal(): void
    {
        $consultation = Consultation::factory()->create();
        $outsider = User::factory()->patient()->create();

        Sanctum::actingAs($outsider);
        $this->postJson("/api/v1/consultations/{$consultation->id}/webrtc-signals", [
            'type' => 'ready',
            'payload' => ['sessionId' => 'nope'],
        ])->assertForbidden();
    }

    public function test_ice_servers_include_configured_turn_server(): void
    {
        config([
            'webrtc.stun_urls' => ['stun:stun.example.com:19302'],
            'webrtc.turn_url' => 'turn:turn.example.com:3478',
            'webrtc.turn_username' => 'doctor',
            'webrtc.turn_credential' => 'secret',
        ]);

        $patient = User::factory()->patient()->create();
        Sanctum::actingAs($patient);

        $this->getJson('/api/v1/webrtc/ice-servers')
            ->assertOk()
            ->assertJsonPath('data.0.urls', 'stun:stun.example.com:19302')
            ->assertJsonPath('data.1.urls', 'turn:turn.example.com:3478')
            ->assertJsonPath('data.1.username', 'doctor')
            ->assertJsonPath('data.1.credential', 'secret');
    }

    public function test_patient_is_notified_when_the_doctor_starts_a_call(): void
    {
        $consultation = Consultation::factory()->create([
            'consultation_type' => 'video',
            'status' => 'scheduled',
        ]);

        Sanctum::actingAs($consultation->doctor);
        $this->postJson("/api/v1/doctor/consultations/{$consultation->id}/webrtc-signals", [
            'type' => 'ready',
            'payload' => ['sessionId' => 'doctor-session'],
        ])->assertCreated();

        $this->postJson("/api/v1/doctor/consultations/{$consultation->id}/webrtc-signals", [
            'type' => 'ready',
            'payload' => ['sessionId' => 'doctor-session-again'],
        ])->assertCreated();

        $this->assertSame(1, Notification::query()
            ->where('user_id', $consultation->patient_id)
            ->where('type', 'consultation_started')
            ->count());

        $notice = Notification::query()->where('type', 'consultation_started')->first();
        $this->assertSame('Video consultation started', $notice->title);
        $this->assertSame($consultation->id, $notice->data['consultation_id']);
        $this->assertSame('video', $notice->data['consultation_type']);
        $this->assertStringContainsString($consultation->doctor->name, $notice->body);

        $text = Consultation::factory()->create([
            'consultation_type' => 'text',
            'status' => 'scheduled',
        ]);
        Sanctum::actingAs($text->doctor);
        $this->postJson("/api/v1/doctor/consultations/{$text->id}/webrtc-signals", [
            'type' => 'ready',
            'payload' => ['sessionId' => 'text-session'],
        ])->assertCreated();

        $this->assertDatabaseMissing('notifications', [
            'user_id' => $text->patient_id,
            'type' => 'consultation_started',
        ]);
    }
}

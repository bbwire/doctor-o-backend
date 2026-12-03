<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Consultation;
use App\Models\ConsultationWebrtcSignal;
use App\Models\Notification;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ConsultationWebrtcSignalController extends Controller
{
    /**
     * ICE servers for peer-to-peer consultation calls.
     */
    public function iceServers(): JsonResponse
    {
        return response()->json([
            'data' => $this->configuredIceServers(),
        ]);
    }

    /**
     * Get WebRTC signals from the other peer (for polling).
     * The latest ready, offer, answer, and leave are always included,
     * along with every ICE candidate still stored for that peer.
     */
    public function index(Request $request, Consultation $consultation): JsonResponse
    {
        $sender = $this->senderFromRoute($request, $consultation);
        $otherSender = $sender === 'doctor' ? 'patient' : 'doctor';

        $base = ConsultationWebrtcSignal::query()
            ->where('consultation_id', $consultation->id)
            ->where('sender', $otherSender);

        $latest = (clone $base)
            ->whereIn('type', ['ready', 'offer', 'answer', 'leave'])
            ->orderByDesc('id')
            ->get()
            ->unique('type');

        $ice = (clone $base)
            ->where('type', 'ice-candidate')
            ->orderBy('id')
            ->get();

        $signals = $latest->merge($ice)->unique('id')->sortBy('id')->values();

        return response()->json([
            'data' => $signals->map(fn (ConsultationWebrtcSignal $s) => [
                'id' => $s->id,
                'type' => $s->type,
                'payload' => $s->payload,
                'created_at' => $s->created_at ? Carbon::parse($s->created_at)->toISOString() : now()->toISOString(),
            ]),
        ]);
    }

    /**
     * Store a WebRTC signal (ready, offer, answer, ice-candidate, or leave).
     */
    public function store(Request $request, Consultation $consultation): JsonResponse
    {
        $sender = $this->senderFromRoute($request, $consultation);

        $payload = $request->input('payload');
        if (is_array($payload) && is_array($payload['candidate'] ?? null)) {
            $nested = $payload['candidate'];
            $payload['sdpMid'] = $payload['sdpMid'] ?? ($nested['sdpMid'] ?? null);
            $payload['sdpMLineIndex'] = $payload['sdpMLineIndex'] ?? ($nested['sdpMLineIndex'] ?? null);
            $payload['candidate'] = is_string($nested['candidate'] ?? null) ? $nested['candidate'] : '';
            $request->merge(['payload' => $payload]);
        }

        $validated = $request->validate([
            'type' => ['required', 'string', 'in:ready,offer,answer,ice-candidate,leave'],
            'payload' => ['required', 'array'],
            'payload.sessionId' => ['required', 'string', 'max:80'],
            'payload.sdp' => ['required_if:type,offer,answer', 'string'],
            'payload.forSession' => ['required_if:type,offer,answer', 'string', 'max:80'],
            'payload.candidate' => ['nullable', 'string'],
            'payload.sdpMid' => ['nullable', 'string', 'max:32'],
            'payload.sdpMLineIndex' => ['nullable', 'integer', 'min:0'],
            'payload.usernameFragment' => ['nullable', 'string', 'max:255'],
        ]);

        $fullPayload = $request->input('payload');
        if (is_array($fullPayload)) {
            $validated['payload'] = $fullPayload;
        }

        $candidateLine = trim((string) ($validated['payload']['candidate'] ?? ''));
        if ($validated['type'] === 'ice-candidate' && $candidateLine === '') {
            return response()->json([
                'data' => [
                    'id' => null,
                    'type' => 'ice-candidate',
                    'created_at' => now()->toISOString(),
                ],
            ], 201);
        }

        $signal = DB::transaction(function () use ($consultation, $sender, $validated) {
            $sessionId = (string) ($validated['payload']['sessionId'] ?? '');
            if ($validated['type'] === 'leave' && $this->leaveTargetsOldSession($consultation, $sender, $sessionId)) {
                return null;
            }

            $this->pruneBeforeStore($consultation, $sender, $validated['type']);

            return ConsultationWebrtcSignal::create([
                'consultation_id' => $consultation->id,
                'sender' => $sender,
                'type' => $validated['type'],
                'payload' => $validated['payload'],
            ]);
        });

        if ($signal === null) {
            return response()->json([
                'data' => [
                    'id' => null,
                    'type' => 'leave',
                    'created_at' => now()->toISOString(),
                ],
            ], 201);
        }

        $createdAtIso = $signal->created_at
            ? Carbon::parse($signal->created_at)->toISOString()
            : now()->toISOString();

        if ($sender === 'doctor' && $validated['type'] === 'ready') {
            $this->notifyPatientCallStarted($consultation);
        }

        return response()->json([
            'data' => [
                'id' => $signal->id,
                'type' => $signal->type,
                'created_at' => $createdAtIso,
            ],
        ], 201);
    }

    /**
     * A leave that arrives after this peer already started a newer session must
     * not wipe that session. The delayed request belongs to the call they left.
     */
    private function leaveTargetsOldSession(Consultation $consultation, string $sender, string $sessionId): bool
    {
        if ($sessionId === '') {
            return false;
        }

        return ConsultationWebrtcSignal::query()
            ->where('consultation_id', $consultation->id)
            ->where('sender', $sender)
            ->whereIn('type', ['ready', 'offer'])
            ->where('payload->sessionId', '!=', $sessionId)
            ->exists();
    }

    /**
     * A new ready/leave replaces that peer's previous session.
     * A new offer/answer drops that peer's previous description and candidates.
     */
    private function pruneBeforeStore(Consultation $consultation, string $sender, string $type): void
    {
        if ($type === 'ice-candidate') {
            return;
        }

        $query = ConsultationWebrtcSignal::query()
            ->where('consultation_id', $consultation->id)
            ->where('sender', $sender);

        if (in_array($type, ['offer', 'answer'], true)) {
            $query->whereIn('type', ['offer', 'answer', 'ice-candidate']);
        }

        $query->delete();
    }

    private function notifyPatientCallStarted(Consultation $consultation): void
    {
        $kind = $consultation->consultation_type;
        if (! in_array($kind, ['audio', 'video'], true) || ! $consultation->patient_id) {
            return;
        }

        $alreadySent = Notification::query()
            ->where('user_id', $consultation->patient_id)
            ->where('type', 'consultation_started')
            ->where('created_at', '>=', now()->subMinutes(3))
            ->where('data->consultation_id', $consultation->id)
            ->exists();

        if ($alreadySent) {
            return;
        }

        $consultation->loadMissing('doctor:id,name');
        $doctorName = trim((string) ($consultation->doctor?->name ?? ''));
        $who = $doctorName !== '' ? $doctorName : 'Your doctor';
        $label = $kind === 'video' ? 'Video' : 'Audio';

        app(NotificationService::class)->createForUser(
            (int) $consultation->patient_id,
            'consultation_started',
            "{$label} consultation started",
            "{$who} is ready. Open the consultation to join.",
            [
                'consultation_id' => $consultation->id,
                'consultation_type' => $kind,
                'doctor_name' => $who,
            ]
        );
    }

    private function senderFromRoute(Request $request, Consultation $consultation): string
    {
        $user = $request->user();
        $isDoctorRoute = str_contains($request->path(), 'doctor/consultations');

        if ($isDoctorRoute) {
            if ($user->id !== (int) $consultation->doctor_id) {
                abort(403, 'You are not the doctor for this consultation.');
            }

            return 'doctor';
        }

        if ($user->id !== (int) $consultation->patient_id) {
            abort(403, 'You are not the patient for this consultation.');
        }

        return 'patient';
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function configuredIceServers(): array
    {
        $servers = [];

        foreach (config('webrtc.stun_urls', []) as $url) {
            if (is_string($url) && $url !== '') {
                $servers[] = ['urls' => $url];
            }
        }

        if ($servers === []) {
            $servers[] = ['urls' => 'stun:stun.l.google.com:19302'];
        }

        $turnUrl = config('webrtc.turn_url');
        if (is_string($turnUrl) && $turnUrl !== '') {
            $turn = ['urls' => $turnUrl];
            $username = config('webrtc.turn_username');
            $credential = config('webrtc.turn_credential');
            if (is_string($username) && $username !== '') {
                $turn['username'] = $username;
            }
            if (is_string($credential) && $credential !== '') {
                $turn['credential'] = $credential;
            }
            $servers[] = $turn;
        }

        return $servers;
    }
}

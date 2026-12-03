<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Consultation;
use App\Models\ConsultationWebrtcSignal;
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
     * Supports ?after_id=123 (preferred) or ?since=ISO8601 for cursor.
     */
    public function index(Request $request, Consultation $consultation): JsonResponse
    {
        $sender = $this->senderFromRoute($request, $consultation);
        $otherSender = $sender === 'doctor' ? 'patient' : 'doctor';

        $query = ConsultationWebrtcSignal::query()
            ->where('consultation_id', $consultation->id)
            ->where('sender', $otherSender);

        $afterId = $request->query('after_id');
        if ($afterId !== null && $afterId !== '') {
            $query->where('id', '>', (int) $afterId);
        } else {
            $since = $request->query('since');
            if ($since) {
                try {
                    $query->where('created_at', '>', Carbon::parse($since));
                } catch (\Throwable) {
                    // ignore invalid since
                }
            }
        }

        $signals = $query->orderBy('id')->get();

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

        $validated = $request->validate([
            'type' => ['required', 'string', 'in:ready,offer,answer,ice-candidate,leave'],
            'payload' => ['required', 'array'],
            'payload.sessionId' => ['required', 'string', 'max:80'],
            'payload.sdp' => ['required_if:type,offer,answer', 'string'],
            'payload.forSession' => ['required_if:type,offer,answer', 'string', 'max:80'],
            'payload.candidate' => ['required_if:type,ice-candidate', 'string'],
        ]);

        $signal = DB::transaction(function () use ($consultation, $sender, $validated) {
            $this->pruneBeforeStore($consultation, $sender, $validated['type']);

            return ConsultationWebrtcSignal::create([
                'consultation_id' => $consultation->id,
                'sender' => $sender,
                'type' => $validated['type'],
                'payload' => $validated['payload'],
            ]);
        });

        $createdAtIso = $signal->created_at
            ? Carbon::parse($signal->created_at)->toISOString()
            : now()->toISOString();

        return response()->json([
            'data' => [
                'id' => $signal->id,
                'type' => $signal->type,
                'created_at' => $createdAtIso,
            ],
        ], 201);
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

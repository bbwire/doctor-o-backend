<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AssignDoctorRequest;
use App\Http\Requests\Admin\BookPatientRequest;
use App\Http\Requests\Admin\ListHealthcareProfessionalsRequest;
use App\Http\Requests\Admin\ListUsersRequest;
use App\Http\Resources\ConsultationResource;
use App\Http\Resources\HealthcareProfessionalResource;
use App\Http\Resources\UserResource;
use App\Models\Consultation;
use App\Models\HealthcareProfessional;
use App\Models\User;
use App\Services\AdminUserService;
use App\Services\AuditLogService;
use App\Services\HealthcareProfessionalService;
use App\Services\PatientConsultationService;
use App\Services\ReceptionDeskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ReceptionDeskController extends Controller
{
    public function __construct(
        private readonly AdminUserService $adminUserService,
        private readonly HealthcareProfessionalService $healthcareProfessionalService,
        private readonly PatientConsultationService $patientConsultationService,
        private readonly ReceptionDeskService $receptionDeskService,
    ) {}

    public function waitingRoom(Request $request): AnonymousResourceCollection
    {
        $perPage = min((int) $request->get('per_page', 15), 100);

        $consultations = Consultation::query()
            ->with(['patient'])
            ->where('status', 'waiting')
            ->whereNull('doctor_id')
            ->orderBy('scheduled_at')
            ->paginate($perPage);

        return ConsultationResource::collection($consultations);
    }

    public function patients(ListUsersRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $filters['role'] = 'patient';

        return UserResource::collection($this->adminUserService->paginate($filters));
    }

    public function patient(User $user): UserResource
    {
        abort_unless($user->isPatient(), 404);

        return new UserResource($user);
    }

    public function patientConsultations(User $user): JsonResponse
    {
        abort_unless($user->isPatient(), 404);

        $consultations = Consultation::query()
            ->with('doctor:id,name')
            ->where('patient_id', $user->id)
            ->orderByDesc('scheduled_at')
            ->limit(20)
            ->get();

        return response()->json([
            'data' => $consultations->map(fn (Consultation $consultation) => [
                'id' => $consultation->id,
                'consultation_number' => $consultation->consultation_number,
                'scheduled_at' => $consultation->scheduled_at?->toISOString(),
                'consultation_type' => $consultation->consultation_type,
                'status' => $consultation->status,
                'reason' => $consultation->reason,
                'doctor' => $consultation->doctor ? [
                    'id' => $consultation->doctor->id,
                    'name' => $consultation->doctor->name,
                ] : null,
            ])->values(),
        ]);
    }

    public function book(BookPatientRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $patient = User::query()->whereKey($validated['patient_id'])->firstOrFail();

        $consultation = $this->patientConsultationService->createForPatient($patient, $validated);

        app(AuditLogService::class)->log(
            $request->user(),
            'consultation.booked_by_receptionist',
            'Booked consultation #'.$consultation->id.' for '.$patient->name,
            Consultation::class,
            $consultation->id,
            [
                'patient_id' => $patient->id,
                'doctor_id' => $consultation->doctor_id,
            ]
        );

        return (new ConsultationResource($consultation))
            ->response()
            ->setStatusCode(201);
    }

    public function assignDoctor(AssignDoctorRequest $request, Consultation $consultation): ConsultationResource
    {
        $updated = $this->receptionDeskService->assignDoctor(
            $request->user(),
            $consultation,
            (int) $request->validated('doctor_id')
        );

        return new ConsultationResource($updated);
    }

    public function doctors(ListHealthcareProfessionalsRequest $request): AnonymousResourceCollection
    {
        $professionals = $this->healthcareProfessionalService->paginate($request->validated());

        return HealthcareProfessionalResource::collection($professionals);
    }

    public function doctor(HealthcareProfessional $healthcareProfessional): HealthcareProfessionalResource
    {
        return new HealthcareProfessionalResource(
            $healthcareProfessional->load(['user', 'institution'])
        );
    }
}

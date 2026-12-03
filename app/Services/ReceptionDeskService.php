<?php

namespace App\Services;

use App\Models\Consultation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReceptionDeskService
{
    public function __construct(private readonly SettingsService $settingsService) {}

    /**
     * Link a waiting-room consultation to a doctor and schedule it.
     */
    public function assignDoctor(User $actor, Consultation $consultation, int $doctorId): Consultation
    {
        $doctor = User::query()
            ->where('id', $doctorId)
            ->where('role', 'doctor')
            ->with('healthcareProfessional')
            ->first();

        $profile = $doctor?->healthcareProfessional;

        if (! $doctor || ! $profile?->is_active || ! $profile?->is_approved) {
            throw ValidationException::withMessages([
                'doctor_id' => ['Select an active, approved doctor.'],
            ]);
        }

        $requestedCategory = $consultation->metadata['requested_category'] ?? null;
        if ($requestedCategory && $profile->speciality !== $requestedCategory) {
            throw ValidationException::withMessages([
                'doctor_id' => ['This doctor is not in the requested speciality.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $consultation, $doctor, $profile) {
            $locked = Consultation::query()->where('id', $consultation->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'waiting' || $locked->doctor_id !== null) {
                throw ValidationException::withMessages([
                    'consultation' => ['This consultation is no longer waiting for a doctor.'],
                ]);
            }

            $scheduledAt = $locked->scheduled_at?->toDateTimeString();
            if (! is_string($scheduledAt) || $scheduledAt === '') {
                throw ValidationException::withMessages([
                    'scheduled_at' => ['This consultation does not have a valid time.'],
                ]);
            }

            $availabilityStart = $profile->availability_start_time;
            $availabilityEnd = $profile->availability_end_time;
            if ($availabilityStart && $availabilityEnd) {
                $time = Carbon::parse($scheduledAt)->format('H:i:s');
                $startTime = $availabilityStart->format('H:i:s');
                $endTime = $availabilityEnd->format('H:i:s');
                if ($time < $startTime || $time > $endTime) {
                    throw ValidationException::withMessages([
                        'doctor_id' => ['This doctor is not available at that time.'],
                    ]);
                }
            }

            $isDoctorSlotTaken = Consultation::query()
                ->where('doctor_id', $doctor->id)
                ->where('status', 'scheduled')
                ->where('scheduled_at', $scheduledAt)
                ->exists();

            if ($isDoctorSlotTaken) {
                throw ValidationException::withMessages([
                    'doctor_id' => ['This doctor is already booked at that date and time.'],
                ]);
            }

            $locked->update([
                'doctor_id' => $doctor->id,
                'status' => 'scheduled',
                'metadata' => array_merge($locked->metadata ?? [], [
                    'assigned_at' => now()->toISOString(),
                    'assigned_by' => 'receptionist',
                    'assigned_by_user_id' => $actor->id,
                ]),
            ]);

            $locked->refresh()->load(['patient', 'doctor.healthcareProfessional.institution']);

            $amount = $this->settingsService->getConsultationAmountForDoctor($profile);
            if ($amount > 0) {
                app(WalletService::class)->chargeForConsultation($locked->patient, $locked, $amount);
            }

            $when = $locked->scheduled_at->format('M j, Y \a\t g:i A');
            $notificationService = app(NotificationService::class);
            $notificationService->createForUser(
                $locked->patient_id,
                'consultation_booked',
                'Appointment confirmed',
                'Your consultation has been assigned to '.$doctor->name.' for '.$when.'.',
                ['consultation_id' => $locked->id]
            );
            $notificationService->createForUser(
                $doctor->id,
                'consultation_booked',
                'New appointment',
                'A consultation has been assigned to you for '.$when.'.',
                ['consultation_id' => $locked->id]
            );
            $notificationService->notifyAdmins(
                'consultation_booked',
                'Patient linked to a doctor',
                $locked->patient?->name.' was linked to '.$doctor->name.' for '.$when.'.',
                ['consultation_id' => $locked->id, 'patient_id' => $locked->patient_id, 'doctor_id' => $doctor->id]
            );

            app(AuditLogService::class)->log(
                $actor,
                'consultation.assigned_by_receptionist',
                'Linked consultation #'.$locked->id.' to '.$doctor->name,
                Consultation::class,
                $locked->id,
                ['doctor_id' => $doctor->id]
            );

            return $locked;
        });
    }
}

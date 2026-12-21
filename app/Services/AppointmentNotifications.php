<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AppointmentNotificationType;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\DoctorSlot;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AppointmentNotifications
{
    public function __construct(private readonly BookingConfirmationQueue $queue)
    {
    }

    public function record(Appointment $appointment, User $patient, DoctorSlot $slot, User $doctor, AppointmentNotificationType $type): void
    {
        $hasEmail = $patient->appointmentEmail() !== null;
        $notification = $patient->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => $type->value,
            'email_dispatch_pending' => $hasEmail,
            'email_processed_at' => $hasEmail ? null : now(),
            'data' => [
                'appointment_id' => $appointment->getKey(),
                'appointment_version' => $appointment->notification_version,
                'booking_reference' => $appointment->booking_reference,
                'doctor_id' => $doctor->getKey(),
                'doctor_name' => $doctor->name,
                'starts_at' => $slot->starts_at->toIso8601String(),
                'ends_at' => $slot->ends_at->toIso8601String(),
            ],
        ]);

        if ($hasEmail) {
            $id = $notification->getKey();
            DB::afterCommit(fn (): bool => $this->queue->enqueuePending($id));
        }
    }

    /** @param list<int> $slotIds */
    public function recordWithdrawals(array $slotIds): void
    {
        Appointment::query()->whereIntegerInRaw('doctor_slot_id', $slotIds)
            ->where('status', AppointmentStatus::Scheduled)->whereHas('reservation')
            ->with(['patient', 'slot.doctor'])
            ->eachById(function (Appointment $appointment): void {
                $appointment->increment('notification_version');
                $slot = $appointment->slot;
                $this->record($appointment, $appointment->patient, $slot, $slot->doctor, AppointmentNotificationType::SlotWithdrawn);
            });
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Exceptions\AppointmentSlotUnavailableException;
use App\Jobs\SendBookingConfirmation;
use App\Models\Appointment;
use App\Models\DoctorSlot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AppointmentService
{
    public function __construct(private readonly BookingConfirmationQueue $confirmations)
    {
    }

    public function book(User $patient, int $slotId): Appointment
    {
        $doctorId = DoctorSlot::query()->findOrFail($slotId, ['doctor_id'])->doctor_id;

        return DB::transaction(function () use ($patient, $slotId, $doctorId): Appointment {
            // Schedule edits and booking take locks in the same order.
            $doctor = User::query()
                ->where('role', UserRole::Doctor)
                ->lockForUpdate()
                ->findOrFail($doctorId, ['id', 'name']);

            $slot = DoctorSlot::query()
                ->where('doctor_id', $doctorId)
                ->lockForUpdate()
                ->findOrFail($slotId);

            if ($slot->withdrawn_at !== null || $slot->starts_at->lte(CarbonImmutable::now('UTC'))) {
                throw new AppointmentSlotUnavailableException();
            }

            if ($slot->reservation()->exists()) {
                throw new AppointmentSlotUnavailableException();
            }

            $appointment = $patient->appointments()->create(['doctor_slot_id' => $slot->getKey()]);

            try {
                $appointment->reservation()->create(['doctor_slot_id' => $slot->getKey()]);
            } catch (UniqueConstraintViolationException $exception) {
                throw new AppointmentSlotUnavailableException(previous: $exception);
            }

            $notification = $patient->notifications()->create([
                'id' => (string) Str::uuid(),
                'type' => SendBookingConfirmation::NOTIFICATION_TYPE,
                'email_dispatch_pending' => true,
                'data' => [
                    'appointment_id' => $appointment->getKey(),
                    'booking_reference' => $appointment->booking_reference,
                    'doctor_id' => $doctor->getKey(),
                    'doctor_name' => $doctor->name,
                    'starts_at' => $slot->starts_at->toIso8601String(),
                    'ends_at' => $slot->ends_at->toIso8601String(),
                ],
            ]);

            $notificationId = $notification->getKey();
            DB::afterCommit(fn (): bool => $this->confirmations->enqueuePending($notificationId));

            return $appointment->setRelation('slot', $slot);
        }, attempts: 3);
    }
}

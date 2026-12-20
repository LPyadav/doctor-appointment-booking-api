<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Enums\AttendeeRelationship;
use App\Enums\BookingFor;
use App\Enums\UserRole;
use App\Exceptions\AppointmentCancellationConflictException;
use App\Exceptions\AppointmentRescheduleConflictException;
use App\Exceptions\AppointmentSlotUnavailableException;
use App\Jobs\SendBookingConfirmation;
use App\Models\Appointment;
use App\Models\DoctorSlot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AppointmentService
{
    public function __construct(
        private readonly BookingConfirmationQueue $confirmations,
        private readonly DoctorAvailabilityService $availability,
    ) {
    }

    /** @return LengthAwarePaginator<int, Appointment> */
    public function listForReceptionist(User $receptionist): LengthAwarePaginator
    {
        return Appointment::query()
            ->assignedToReceptionist($receptionist)
            ->with('slot')
            ->orderByDesc('id')
            ->paginate(50);
    }

    /** @param array{name: string, relationship: AttendeeRelationship}|null $attendee */
    public function book(User $patient, int $slotId, ?array $attendee = null): Appointment
    {
        $doctorId = DoctorSlot::query()->findOrFail($slotId, ['doctor_id'])->doctor_id;

        return DB::transaction(function () use ($patient, $slotId, $doctorId, $attendee): Appointment {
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

            $appointment = $patient->appointments()->create([
                'doctor_slot_id' => $slot->getKey(),
                'booked_for' => $attendee === null ? BookingFor::Self : BookingFor::Other,
                'attendee_name' => $attendee['name'] ?? null,
                'attendee_relationship' => $attendee['relationship'] ?? null,
            ]);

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

    public function cancel(User $actor, Appointment $appointment, string $reason): Appointment
    {
        $doctorId = $appointment->slot()->firstOrFail(['doctor_id'])->doctor_id;

        return DB::transaction(function () use ($actor, $appointment, $reason, $doctorId): Appointment {
            $doctor = User::query()->lockForUpdate()->findOrFail($doctorId, ['id']);
            $lockedAppointment = Appointment::query()->lockForUpdate()->findOrFail($appointment->getKey());
            Gate::forUser($actor)->authorize('cancel', $lockedAppointment);

            $sourceSlot = $lockedAppointment->slot()->where('doctor_id', $doctorId)
                ->firstOrFail(['id', 'starts_at', 'ends_at']);
            $slots = $this->availability->lockSlotsForRelease($doctor, $sourceSlot);
            $slot = $slots->find($lockedAppointment->doctor_slot_id);
            $now = CarbonImmutable::now('UTC');

            if (!$slot instanceof DoctorSlot || $lockedAppointment->status !== AppointmentStatus::Scheduled) {
                throw new AppointmentCancellationConflictException('Only scheduled appointments can be cancelled.');
            }

            if ($slot->starts_at->lte($now)) {
                throw new AppointmentCancellationConflictException('Cancel the appointment before its start time.');
            }

            if ($lockedAppointment->reservation()->delete() !== 1) {
                throw new AppointmentCancellationConflictException('The appointment has no active reservation.');
            }

            $lockedAppointment->update([
                'status' => AppointmentStatus::Cancelled,
                'cancelled_at' => $now,
                'cancellation_reason' => $reason,
            ]);

            $this->availability->reconcileAfterRelease($doctor, $slot, $slots, $now);

            return $lockedAppointment->setRelation('slot', $slot);
        }, attempts: 3);
    }

    public function reschedule(User $actor, Appointment $appointment, int $targetSlotId): Appointment
    {
        $doctorId = $appointment->slot()->firstOrFail(['doctor_id'])->doctor_id;

        return DB::transaction(function () use ($actor, $appointment, $targetSlotId, $doctorId): Appointment {
            $doctor = User::query()->lockForUpdate()->findOrFail($doctorId, ['id']);
            $lockedAppointment = Appointment::query()->lockForUpdate()->findOrFail($appointment->getKey());
            Gate::forUser($actor)->authorize('reschedule', $lockedAppointment);

            if ($lockedAppointment->status !== AppointmentStatus::Scheduled) {
                throw new AppointmentRescheduleConflictException('Only scheduled appointments can be rescheduled.');
            }

            $sourceSlotId = $lockedAppointment->doctor_slot_id;

            if ($targetSlotId === $sourceSlotId) {
                throw ValidationException::withMessages(['target_slot_id' => 'Choose a different slot.']);
            }

            $targetDoctorId = DoctorSlot::query()->findOrFail($targetSlotId, ['doctor_id'])->doctor_id;

            if ($targetDoctorId !== $doctorId) {
                throw ValidationException::withMessages(['target_slot_id' => 'Choose a slot with the same doctor.']);
            }

            $sourceSlot = $lockedAppointment->slot()->where('doctor_id', $doctorId)
                ->firstOrFail(['id', 'starts_at', 'ends_at']);
            $slots = $this->availability->lockSlotsForRelease($doctor, $sourceSlot, $targetSlotId);
            $source = $slots->find($sourceSlotId);
            $target = $slots->find($targetSlotId);
            $now = CarbonImmutable::now('UTC');

            if (!$source instanceof DoctorSlot || !$source->reservation_exists) {
                throw new AppointmentRescheduleConflictException('The appointment has no active reservation.');
            }

            if ($source->starts_at->lte($now)) {
                throw new AppointmentRescheduleConflictException('Reschedule the appointment before its start time.');
            }

            if (!$target instanceof DoctorSlot || $target->withdrawn_at !== null
                || $target->starts_at->lte($now) || $target->reservation_exists) {
                throw new AppointmentSlotUnavailableException();
            }

            try {
                $lockedAppointment->update(['doctor_slot_id' => $target->getKey()]);
            } catch (UniqueConstraintViolationException $exception) {
                throw new AppointmentSlotUnavailableException(previous: $exception);
            }

            $this->availability->reconcileAfterRelease($doctor, $source, $slots, $now, $target->getKey());

            return $lockedAppointment->setRelation('slot', $target);
        }, attempts: 3);
    }
}

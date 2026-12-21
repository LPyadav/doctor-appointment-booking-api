<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AppointmentNotificationType;
use App\Enums\AppointmentStatus;
use App\Enums\AttendeeRelationship;
use App\Enums\BookingFor;
use App\Enums\UserRole;
use App\Exceptions\AppointmentCancellationConflictException;
use App\Exceptions\AppointmentConflictException;
use App\Exceptions\AppointmentRescheduleConflictException;
use App\Exceptions\AppointmentSlotUnavailableException;
use App\Models\Appointment;
use App\Models\DoctorSlot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class AppointmentService
{
    public function __construct(
        private readonly AppointmentNotifications $notifications,
        private readonly DoctorAvailabilityService $availability,
    ) {
    }

    /**
     * @param array{doctor_id?: int|string, status?: string, starts_from?: string, starts_before?: string,
     *     sort?: string, per_page?: int|string} $filters
     * @return LengthAwarePaginator<int, Appointment>
     */
    public function listFor(User $viewer, array $filters): LengthAwarePaginator
    {
        return Appointment::query()
            ->visibleTo($viewer)
            ->with(['slot', 'patient:id,name'])
            ->when(isset($filters['doctor_id']), fn (Builder $query): Builder =>
                $query->where('doctor_slots.doctor_id', $filters['doctor_id']))
            ->when(isset($filters['status']), fn (Builder $query): Builder =>
                $query->where('appointments.status', $filters['status']))
            ->when(isset($filters['starts_from']), fn (Builder $query): Builder =>
                $query->where('doctor_slots.starts_at', '>=', CarbonImmutable::parse($filters['starts_from'], 'UTC')->utc()))
            ->when(isset($filters['starts_before']), fn (Builder $query): Builder =>
                $query->where('doctor_slots.starts_at', '<', CarbonImmutable::parse($filters['starts_before'], 'UTC')->utc()))
            ->orderBy('doctor_slots.starts_at', ($filters['sort'] ?? 'starts_at') === '-starts_at' ? 'desc' : 'asc')
            ->orderBy('appointments.id')
            ->paginate((int) ($filters['per_page'] ?? 50))
            ->appends($filters);
    }

    /** @param array{name: string, relationship: AttendeeRelationship}|null $attendee */
    public function book(User $actor, int $slotId, ?array $attendee = null, ?int $patientId = null): Appointment
    {
        $doctorId = DoctorSlot::query()->findOrFail($slotId, ['doctor_id'])->doctor_id;

        return DB::transaction(function () use ($actor, $slotId, $doctorId, $attendee, $patientId): Appointment {
            // Schedule edits and booking take locks in the same order.
            $doctor = User::query()
                ->where('role', UserRole::Doctor)
                ->lockForUpdate()
                ->findOrFail($doctorId, ['id', 'name']);
            $patient = User::query()->where('role', UserRole::Patient)
                ->lockForUpdate()->find($patientId ?? $actor->getKey());
            Gate::forUser($actor)->authorize('bookWithDoctor', [Appointment::class, $doctor]);

            if ($patient === null || ($actor->role === UserRole::Receptionist
                && !User::query()->bookableForDoctor($doctor)->whereKey($patient->getKey())->exists())) {
                throw ValidationException::withMessages(['patient_id' => 'Choose a patient available to this doctor.']);
            }

            $slot = DoctorSlot::query()
                ->where('doctor_id', $doctorId)
                ->lockForUpdate()
                ->findOrFail($slotId);

            $now = CarbonImmutable::now('UTC');
            if ($slot->withdrawn_at !== null || $slot->starts_at->lte($now)) {
                throw new AppointmentSlotUnavailableException();
            }

            $this->assertSlotUnoccupied($slot);
            $this->assertUpcomingBookingLimit($patient, $now);
            if ($attendee === null) {
                $this->assertPatientAvailable($patient->getKey(), $slot);
            }

            $appointment = $patient->appointments()->create([
                'doctor_slot_id' => $slot->getKey(),
                'booked_by_user_id' => $actor->getKey(),
                'booked_for' => $attendee === null ? BookingFor::Self : BookingFor::Other,
                'attendee_name' => $attendee['name'] ?? null,
                'attendee_relationship' => $attendee['relationship'] ?? null,
            ]);

            try {
                $appointment->reservation()->create(['doctor_slot_id' => $slot->getKey()]);
            } catch (UniqueConstraintViolationException $exception) {
                throw new AppointmentSlotUnavailableException(previous: $exception);
            }

            $this->notifications->record($appointment, $patient, $slot, $doctor, AppointmentNotificationType::Confirmed);

            return $appointment->setRelation('slot', $slot);
        }, attempts: 3);
    }

    public function cancel(User $actor, Appointment $appointment, string $reason): Appointment
    {
        $doctorId = $appointment->slot()->firstOrFail(['doctor_id'])->doctor_id;

        return DB::transaction(function () use ($actor, $appointment, $reason, $doctorId): Appointment {
            $doctor = User::query()->lockForUpdate()->findOrFail($doctorId, ['id', 'name']);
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
                'notification_version' => $lockedAppointment->notification_version + 1,
            ]);

            $this->availability->reconcileAfterRelease($doctor, $slot, $now);
            $this->notifications->record($lockedAppointment, $lockedAppointment->patient, $slot, $doctor, AppointmentNotificationType::Cancelled);

            return $lockedAppointment->setRelation('slot', $slot);
        }, attempts: 3);
    }

    public function reschedule(User $actor, Appointment $appointment, int $targetSlotId): Appointment
    {
        $doctorId = $appointment->slot()->firstOrFail(['doctor_id'])->doctor_id;

        return DB::transaction(function () use ($actor, $appointment, $targetSlotId, $doctorId): Appointment {
            $doctor = User::query()->lockForUpdate()->findOrFail($doctorId, ['id', 'name']);
            $lockedAppointment = Appointment::query()->lockForUpdate()->findOrFail($appointment->getKey());
            if ($lockedAppointment->booked_for === BookingFor::Self) {
                $this->lockPatient($lockedAppointment->patient_id);
            }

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

            $this->assertSlotUnoccupied($target, $lockedAppointment->getKey());
            if ($lockedAppointment->booked_for === BookingFor::Self) {
                $this->assertPatientAvailable($lockedAppointment->patient_id, $target, $lockedAppointment->getKey());
            }

            try {
                $lockedAppointment->update([
                    'doctor_slot_id' => $target->getKey(),
                    'notification_version' => $lockedAppointment->notification_version + 1,
                ]);
            } catch (UniqueConstraintViolationException $exception) {
                throw new AppointmentSlotUnavailableException(previous: $exception);
            }

            $this->availability->reconcileAfterRelease($doctor, $source, $now);
            $this->notifications->record($lockedAppointment, $lockedAppointment->patient, $target, $doctor, AppointmentNotificationType::Rescheduled);

            return $lockedAppointment->setRelation('slot', $target);
        }, attempts: 3);
    }

    public function recordAttendance(User $actor, Appointment $appointment, AppointmentStatus $status): Appointment
    {
        $doctorId = $appointment->slot()->firstOrFail(['doctor_id'])->doctor_id;

        return DB::transaction(function () use ($actor, $appointment, $doctorId, $status): Appointment {
            User::query()->lockForUpdate()->findOrFail($doctorId, ['id']);
            $locked = Appointment::query()->lockForUpdate()->findOrFail($appointment->getKey());
            Gate::forUser($actor)->authorize('recordAttendance', $locked);
            $slot = $locked->slot;

            if ($locked->status === AppointmentStatus::Cancelled || $slot->ends_at->isFuture()
                || !in_array($status, [AppointmentStatus::Scheduled, AppointmentStatus::Completed, AppointmentStatus::NoShow], true)) {
                throw new AppointmentConflictException('Attendance can only be changed for a non-cancelled appointment that has ended.');
            }

            try {
                $locked->reservation()->firstOrCreate([], ['doctor_slot_id' => $slot->getKey()]);
            } catch (UniqueConstraintViolationException $exception) {
                throw new AppointmentSlotUnavailableException(previous: $exception);
            }

            if ($locked->status !== $status) {
                $locked->update(['status' => $status, 'notification_version' => $locked->notification_version + 1]);
            }

            return $locked;
        }, attempts: 3);
    }

    private function lockPatient(int $patientId): void
    {
        User::query()->where('role', UserRole::Patient)->lockForUpdate()->findOrFail($patientId, ['id']);
    }

    private function assertUpcomingBookingLimit(User $patient, CarbonImmutable $now): void
    {
        $limit = max(1, (int) config('appointments.upcoming_limit'));
        $upcoming = $patient->appointments()->where('status', AppointmentStatus::Scheduled)
            ->whereHas('slot', static fn (Builder $slot): Builder => $slot->where('starts_at', '>', $now))
            ->count();

        if ($upcoming >= $limit) {
            throw new AppointmentConflictException("This account has reached its upcoming booking limit of {$limit}.");
        }
    }

    private function assertSlotUnoccupied(DoctorSlot $slot, ?int $ignoredAppointmentId = null): void
    {
        $occupied = DoctorSlot::query()->where('doctor_id', $slot->doctor_id)
            ->where('starts_at', '<', $slot->ends_at)
            ->where('ends_at', '>', $slot->starts_at)
            ->whereHas('reservation', static fn (Builder $reservation): Builder =>
                $reservation->when($ignoredAppointmentId !== null, static fn (Builder $query): Builder =>
                    $query->where('appointment_id', '!=', $ignoredAppointmentId)))
            ->exists();

        if ($occupied) {
            throw new AppointmentSlotUnavailableException();
        }
    }

    private function assertPatientAvailable(int $patientId, DoctorSlot $slot, ?int $ignoredAppointmentId = null): void
    {
        $overlaps = Appointment::query()->where('patient_id', $patientId)
            ->where('status', AppointmentStatus::Scheduled)
            ->where('booked_for', BookingFor::Self)
            ->when($ignoredAppointmentId !== null, static fn (Builder $query): Builder => $query->whereKeyNot($ignoredAppointmentId))
            ->whereHas('slot', static fn (Builder $slots): Builder =>
                $slots->where('starts_at', '<', $slot->ends_at)->where('ends_at', '>', $slot->starts_at))
            ->exists();

        if ($overlaps) {
            throw new AppointmentConflictException('You already have an overlapping appointment for yourself.');
        }
    }
}

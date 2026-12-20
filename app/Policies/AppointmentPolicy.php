<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\User;

class AppointmentPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Appointment $appointment): bool
    {
        return Appointment::query()->whereKey($appointment->getKey())->visibleTo($user)->exists();
    }

    public function create(User $user): bool
    {
        return $user->role === UserRole::Patient || $user->role === UserRole::Receptionist;
    }

    public function bookWithDoctor(User $user, User $doctor): bool
    {
        return $user->role === UserRole::Patient
            || ($user->role === UserRole::Receptionist && $doctor->receptionists()->whereKey($user->getKey())->exists());
    }

    public function recordAttendance(User $user, Appointment $appointment): bool
    {
        return $user->role !== UserRole::Patient && $this->view($user, $appointment);
    }

    public function cancel(User $user, Appointment $appointment): bool
    {
        return $this->canEdit($user, $appointment);
    }

    public function reschedule(User $user, Appointment $appointment): bool
    {
        return $this->canEdit($user, $appointment);
    }

    private function canEdit(User $user, Appointment $appointment): bool
    {
        return ($user->role === UserRole::Patient && $appointment->patient_id === $user->getKey())
            || $this->isAssignedReceptionist($user, $appointment);
    }

    private function isAssignedReceptionist(User $user, Appointment $appointment): bool
    {
        return $user->role === UserRole::Receptionist && Appointment::query()
            ->whereKey($appointment->getKey())
            ->assignedToReceptionist($user)
            ->exists();
    }
}

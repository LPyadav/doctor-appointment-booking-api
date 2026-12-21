<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AppointmentPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [UserRole::Patient, UserRole::Doctor, UserRole::Receptionist], true);
    }

    public function view(User $user, Appointment $appointment): bool
    {
        return match ($user->role) {
            UserRole::Patient => $appointment->patient_id === $user->getKey(),
            UserRole::Doctor => $appointment->slot->doctor_id === $user->getKey(),
            UserRole::Receptionist => $this->isAssignedReceptionist($user, $appointment),
            default => false,
        };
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
        return in_array($user->role, [UserRole::Doctor, UserRole::Receptionist], true) && $this->view($user, $appointment);
    }

    public function cancel(User $user, Appointment $appointment): bool
    {
        return ($user->role === UserRole::Doctor && $appointment->slot->doctor_id === $user->getKey())
            || $this->canEdit($user, $appointment);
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
        return $user->role === UserRole::Receptionist && DB::table('doctor_receptionists')
            ->where('doctor_id', $appointment->slot->doctor_id)
            ->where('receptionist_id', $user->getKey())->exists();
    }
}

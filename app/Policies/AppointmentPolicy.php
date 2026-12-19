<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\User;

class AppointmentPolicy
{
    public function create(User $user): bool
    {
        return $user->role === UserRole::Patient;
    }

    public function cancel(User $user, Appointment $appointment): bool
    {
        return $user->role === UserRole::Patient && $appointment->patient_id === $user->getKey();
    }
}

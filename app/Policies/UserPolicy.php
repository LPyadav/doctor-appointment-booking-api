<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

class UserPolicy
{
    public function manageReceptionists(User $user): bool
    {
        return $user->role === UserRole::Doctor;
    }

    public function viewBookableSlots(User $user, User $doctor): bool
    {
        return $user->role === UserRole::Patient
            || ($user->role === UserRole::Receptionist && $doctor->receptionists()->whereKey($user->getKey())->exists());
    }

    public function managePatients(User $user, User $doctor): bool
    {
        return $doctor->role === UserRole::Doctor && match ($user->role) {
            UserRole::Doctor => $user->is($doctor),
            UserRole::Receptionist => $doctor->receptionists()->whereKey($user->getKey())->exists(),
            default => false,
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

class AppointmentPolicy
{
    public function create(User $user): bool
    {
        return $user->role === UserRole::Patient;
    }
}

<?php

declare(strict_types=1);

namespace App\Enums;

enum UserRole: string
{
    case Doctor = 'doctor';
    case Patient = 'patient';
    case Receptionist = 'receptionist';
}

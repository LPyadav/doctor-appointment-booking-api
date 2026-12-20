<?php

declare(strict_types=1);

namespace App\Enums;

enum AttendeeRelationship: string
{
    case FamilyMember = 'family_member';
    case Friend = 'friend';
}

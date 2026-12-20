<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\UserRole;
use PHPUnit\Framework\TestCase;

class UserRoleTest extends TestCase
{
    public function test_roles_use_the_expected_persistent_values(): void
    {
        self::assertSame(UserRole::Doctor, UserRole::tryFrom('doctor'));
        self::assertSame(UserRole::Patient, UserRole::tryFrom('patient'));
        self::assertSame(UserRole::Receptionist, UserRole::tryFrom('receptionist'));
    }

    public function test_an_unsupported_role_is_rejected(): void
    {
        self::assertNull(UserRole::tryFrom('admin'));
    }
}

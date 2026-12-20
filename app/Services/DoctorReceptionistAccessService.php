<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class DoctorReceptionistAccessService
{
    /** @return LengthAwarePaginator<int, User> */
    public function listForDoctor(User $doctor): LengthAwarePaginator
    {
        return $doctor->receptionists()
            ->where('users.role', UserRole::Receptionist)
            ->orderBy('users.id')
            ->paginate(50);
    }

    public function grant(User $doctor, User $receptionist): void
    {
        DB::transaction(function () use ($doctor, $receptionist): void {
            $lockedDoctor = $this->lockDoctor($doctor);
            $receptionistId = User::query()->where('role', UserRole::Receptionist)
                ->findOrFail($receptionist->getKey(), ['id'])->getKey();

            $lockedDoctor->receptionists()->syncWithoutDetaching([$receptionistId]);
        }, attempts: 3);
    }

    public function revoke(User $doctor, User $receptionist): void
    {
        DB::transaction(function () use ($doctor, $receptionist): void {
            $this->lockDoctor($doctor)->receptionists()->detach($receptionist->getKey());
        }, attempts: 3);
    }

    /** Serialize access changes with appointment edits for the same doctor. */
    private function lockDoctor(User $doctor): User
    {
        return User::query()->where('role', UserRole::Doctor)->lockForUpdate()->findOrFail($doctor->getKey());
    }
}

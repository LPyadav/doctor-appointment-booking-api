<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

final class DoctorPatientService
{
    /** @return LengthAwarePaginator<int, User> */
    public function search(User $doctor, ?string $search): LengthAwarePaginator
    {
        return User::query()->bookableForDoctor($doctor)
            ->when($search !== null, static fn (Builder $patients): Builder =>
                $patients->whereLike('name', "%{$search}%"))
            ->orderBy('name')->orderBy('id')->paginate(30)->appends(['search' => $search]);
    }

    public function registerWalkIn(User $actor, User $doctor, string $name, ?string $contactEmail): User
    {
        return DB::transaction(static function () use ($actor, $doctor, $name, $contactEmail): User {
            $lockedDoctor = User::query()->lockForUpdate()->findOrFail($doctor->getKey());
            Gate::forUser($actor)->authorize('managePatients', $lockedDoctor);

            $patient = new User();
            $patient->forceFill([
                'name' => $name,
                'email' => 'walk-in-'.Str::ulid()->toBase32().'@appointments.invalid',
                'password' => Str::random(40),
                'role' => UserRole::Patient,
                'walk_in_doctor_id' => $lockedDoctor->getKey(),
                'walk_in_contact_email' => $contactEmail,
            ])->save();

            return $patient;
        }, attempts: 3);
    }
}

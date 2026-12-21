<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    use HasApiTokens;
    /** @use HasFactory<UserFactory> */
    use HasFactory;
    use Notifiable;

    /** @return HasMany<DoctorAvailability, $this> */
    public function availabilities(): HasMany
    {
        return $this->hasMany(DoctorAvailability::class, 'doctor_id');
    }

    /** @return HasOne<DoctorWeeklyAvailability, $this> */
    public function weeklyAvailability(): HasOne
    {
        return $this->hasOne(DoctorWeeklyAvailability::class, 'doctor_id');
    }

    /** @return HasMany<DoctorAvailabilityClosure, $this> */
    public function availabilityClosures(): HasMany
    {
        return $this->hasMany(DoctorAvailabilityClosure::class, 'doctor_id');
    }

    /** @return BelongsToMany<User, $this> */
    public function receptionists(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'doctor_receptionists', 'doctor_id', 'receptionist_id')
            ->withTimestamps();
    }

    /** @return HasMany<Appointment, $this> */
    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class, 'patient_id');
    }

    /** @param Builder<User> $query */
    #[Scope]
    protected function bookableForDoctor(Builder $query, User $doctor): void
    {
        $query->where('role', UserRole::Patient)
            ->where(static function (Builder $patients) use ($doctor): void {
                $patients->where('walk_in_doctor_id', $doctor->getKey())
                    ->orWhereHas('appointments.slot', static fn (Builder $slots): Builder =>
                        $slots->where('doctor_id', $doctor->getKey()));
            });
    }

    public function appointmentEmail(): ?string
    {
        return $this->walk_in_doctor_id === null ? $this->email : $this->walk_in_contact_email;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'immutable_datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
        ];
    }
}

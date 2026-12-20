<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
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

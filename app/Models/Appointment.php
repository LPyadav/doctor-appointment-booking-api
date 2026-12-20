<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AppointmentStatus;
use App\Enums\AttendeeRelationship;
use App\Enums\BookingFor;
use Database\Factories\AppointmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'doctor_slot_id',
    'booked_for',
    'attendee_name',
    'attendee_relationship',
    'status',
    'cancelled_at',
    'cancellation_reason',
])]
class Appointment extends Model
{
    /** @use HasFactory<AppointmentFactory> */
    use HasFactory;
    use HasUlids;

    /** @var array<string, string> */
    protected $attributes = ['status' => 'scheduled', 'booked_for' => 'self'];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['booking_reference'];
    }

    /** @return BelongsTo<User, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'patient_id');
    }

    /** @return BelongsTo<DoctorSlot, $this> */
    public function slot(): BelongsTo
    {
        return $this->belongsTo(DoctorSlot::class, 'doctor_slot_id');
    }

    /** @return HasOne<SlotReservation, $this> */
    public function reservation(): HasOne
    {
        return $this->hasOne(SlotReservation::class);
    }

    /** @param Builder<Appointment> $query */
    #[Scope]
    protected function assignedToReceptionist(Builder $query, User $receptionist): void
    {
        $query->whereHas('slot.doctor.receptionists', static fn (Builder $users): Builder =>
            $users->whereKey($receptionist->getKey()));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => AppointmentStatus::class,
            'booked_for' => BookingFor::class,
            'attendee_relationship' => AttendeeRelationship::class,
            'cancelled_at' => 'immutable_datetime',
        ];
    }
}

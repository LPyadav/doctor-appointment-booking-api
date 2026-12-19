<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\DoctorSlotFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['doctor_id', 'starts_at', 'ends_at'])]
class DoctorSlot extends Model
{
    /** @use HasFactory<DoctorSlotFactory> */
    use HasFactory;

    /** @return BelongsTo<DoctorAvailability, $this> */
    public function availability(): BelongsTo
    {
        return $this->belongsTo(DoctorAvailability::class, 'doctor_availability_id');
    }

    /** @return BelongsTo<User, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'doctor_id');
    }

    /** @return HasOne<SlotReservation, $this> */
    public function reservation(): HasOne
    {
        return $this->hasOne(SlotReservation::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'withdrawn_at' => 'immutable_datetime',
        ];
    }
}

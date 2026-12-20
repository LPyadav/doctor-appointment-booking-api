<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\DoctorAvailabilityFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['starts_at', 'ends_at', 'slot_duration_minutes', 'weekly_date', 'manual_day_starts_at', 'manual_day_ends_at'])]
class DoctorAvailability extends Model
{
    /** @use HasFactory<DoctorAvailabilityFactory> */
    use HasFactory;

    /** @return BelongsTo<User, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'doctor_id');
    }

    /** @return HasMany<DoctorSlot, $this> */
    public function slots(): HasMany
    {
        return $this->hasMany(DoctorSlot::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'manual_day_starts_at' => 'immutable_datetime',
            'manual_day_ends_at' => 'immutable_datetime',
            'slot_duration_minutes' => 'integer',
        ];
    }
}

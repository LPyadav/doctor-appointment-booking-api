<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\DoctorWeeklyAvailabilityFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['timezone', 'slot_duration_minutes', 'days'])]
class DoctorWeeklyAvailability extends Model
{
    /** @use HasFactory<DoctorWeeklyAvailabilityFactory> */
    use HasFactory;

    /** @return BelongsTo<User, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'doctor_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'slot_duration_minutes' => 'integer',
            'days' => 'array',
        ];
    }
}

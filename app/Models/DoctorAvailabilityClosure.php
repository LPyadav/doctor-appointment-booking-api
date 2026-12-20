<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\DoctorAvailabilityClosureFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['closed_on', 'timezone', 'starts_at', 'ends_at'])]
class DoctorAvailabilityClosure extends Model
{
    /** @use HasFactory<DoctorAvailabilityClosureFactory> */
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
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
        ];
    }
}

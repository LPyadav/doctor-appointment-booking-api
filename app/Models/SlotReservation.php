<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\SlotReservationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['doctor_slot_id'])]
class SlotReservation extends Model
{
    /** @use HasFactory<SlotReservationFactory> */
    use HasFactory;

    /** @return BelongsTo<Appointment, $this> */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    /** @return BelongsTo<DoctorSlot, $this> */
    public function slot(): BelongsTo
    {
        return $this->belongsTo(DoctorSlot::class, 'doctor_slot_id');
    }
}

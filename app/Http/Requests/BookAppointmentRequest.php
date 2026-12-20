<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\AttendeeRelationship;
use App\Enums\BookingFor;
use App\Enums\UserRole;
use App\Models\Appointment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BookAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Appointment::class) ?? false;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'doctor_slot_id' => ['bail', 'required', 'integer', 'min:1', 'exists:doctor_slots,id'],
            'patient_id' => [
                Rule::excludeIf($this->user()?->role !== UserRole::Receptionist),
                'bail', 'required', 'integer', 'min:1',
                Rule::exists('users', 'id')->where('role', UserRole::Patient->value),
            ],
            'booked_for' => ['bail', 'sometimes', 'required', Rule::enum(BookingFor::class)],
            'attendee' => ['bail', 'missing_unless:booked_for,other', 'required_if:booked_for,other', 'array:name,relationship'],
            'attendee.name' => ['bail', 'required_if:booked_for,other', 'string', 'max:120'],
            'attendee.relationship' => ['bail', 'required_if:booked_for,other', Rule::enum(AttendeeRelationship::class)],
        ];
    }

    /** @return array{name: string, relationship: AttendeeRelationship}|null */
    public function attendee(): ?array
    {
        $attendee = $this->validated('attendee');

        return $attendee === null ? null : [
            'name' => $attendee['name'],
            'relationship' => AttendeeRelationship::from($attendee['relationship']),
        ];
    }
}

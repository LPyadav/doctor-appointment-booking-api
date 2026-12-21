<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\DoctorAvailability;
use App\Models\DoctorSlot;
use App\Models\SlotReservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class DoctorSlotListingTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string DATE = '2030-01-06';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse(self::DATE.' 10:00:00', 'UTC'));
    }

    public function test_a_patient_sees_only_the_selected_doctors_bookable_slots_in_start_order(): void
    {
        $doctor = User::factory()->doctor()->create();
        $otherDoctor = User::factory()->doctor()->create();
        $patient = User::factory()->create();
        $window = $this->window($doctor);

        $later = $this->slot($window, '14:00');
        $earlier = $this->slot($window, '12:00');
        $this->slot($window, '09:00');
        $this->slot($window, '10:00');
        $booked = $this->slot($window, '11:00');
        $appointment = Appointment::factory()->for($booked, 'slot')->create();
        SlotReservation::factory()->for($appointment)->create();

        $withdrawn = $this->slot($window, '13:00');
        $withdrawn->withdrawn_at = now();
        $withdrawn->save();

        $this->slot($this->window($otherDoctor), '11:00');
        $nextDay = $this->slot($this->window($doctor, '2030-01-07'), '11:00');

        $this->withToken($patient->createToken('slots')->plainTextToken)
            ->getJson($this->url($doctor).'?date='.self::DATE)
            ->assertOk()
            ->assertJsonPath('status', 200)
            ->assertJsonPath('message', 'Available slots retrieved.')
            ->assertJsonStructure([
                'data',
                'links' => ['first', 'last', 'prev', 'next'],
                'meta' => ['current_page', 'per_page', 'total'],
            ])
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $earlier->getKey())
            ->assertJsonPath('data.0.starts_at', '2030-01-06T12:00:00+00:00')
            ->assertJsonPath('data.0.ends_at', '2030-01-06T13:00:00+00:00')
            ->assertJsonPath('data.1.id', $later->getKey())
            ->assertJsonPath('meta.total', 2);

        $this->getJson($this->url($doctor))
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.2.id', $nextDay->getKey());
    }

    public function test_a_date_with_no_bookable_slots_returns_an_empty_list(): void
    {
        $doctor = User::factory()->doctor()->create();
        $patient = User::factory()->create();

        $this->withToken($patient->createToken('slots')->plainTextToken)
            ->getJson($this->url($doctor).'?date='.self::DATE)
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 0);
    }

    public function test_guests_and_doctors_cannot_use_the_patient_slot_listing(): void
    {
        $doctor = User::factory()->doctor()->create();

        $this->getJson($this->url($doctor))->assertUnauthorized();
        $this->withToken($doctor->createToken('slots')->plainTextToken)
            ->getJson($this->url($doctor))
            ->assertForbidden();
    }

    public function test_a_patient_id_is_not_a_doctor_and_an_invalid_date_is_rejected(): void
    {
        $patient = User::factory()->create();
        $doctor = User::factory()->doctor()->create();
        $this->withToken($patient->createToken('slots')->plainTextToken);

        $this->getJson($this->url($patient))->assertNotFound();
        $this->getJson($this->url($doctor).'?date=2030-02-30')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date');
    }

    private function url(User $doctor): string
    {
        return '/api/doctors/'.$doctor->getKey().'/slots';
    }

    private function window(User $doctor, string $date = self::DATE): DoctorAvailability
    {
        return DoctorAvailability::factory()->for($doctor, 'doctor')->create([
            'starts_at' => CarbonImmutable::parse($date.' 09:00', 'UTC'),
            'ends_at' => CarbonImmutable::parse($date.' 15:00', 'UTC'),
            'slot_duration_minutes' => 60,
        ]);
    }

    private function slot(DoctorAvailability $window, string $time): DoctorSlot
    {
        $startsAt = CarbonImmutable::parse($window->starts_at->toDateString().' '.$time, 'UTC');

        return DoctorSlot::factory()->for($window, 'availability')->create(['starts_at' => $startsAt]);
    }
}

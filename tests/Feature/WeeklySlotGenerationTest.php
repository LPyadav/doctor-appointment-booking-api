<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DoctorAvailability;
use App\Models\DoctorSlot;
use App\Models\DoctorWeeklyAvailability;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WeeklySlotGenerationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string SUNDAY = '2030-01-06';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2030-01-05 12:00:00', 'UTC'));
    }

    public function test_sunday_slots_skip_lunch_partial_breaks_and_short_remainders_on_the_local_grid(): void
    {
        $schedule = $this->sundaySchedule([
            [
                'start_time' => '10:00',
                'end_time' => '17:00',
                'breaks' => [
                    ['start_time' => '13:00', 'end_time' => '14:00', 'label' => 'Lunch'],
                    ['start_time' => '15:00', 'end_time' => '15:30', 'label' => 'Break'],
                ],
            ],
            ['start_time' => '18:00', 'end_time' => '19:30'],
        ]);

        $this->generate($schedule, self::SUNDAY, 6);
        $slots = $this->publishedSlots($schedule);

        self::assertSame(['04:30', '05:30', '06:30', '08:30', '10:30', '12:30'], $slots->map(
            static fn (DoctorSlot $slot): string => $slot->starts_at->format('H:i'),
        )->all());
        self::assertSame('13:30', $slots->last()->ends_at->format('H:i'));
        self::assertSame(self::SUNDAY, DoctorAvailability::query()->sole()->weekly_date);

        $this->generate($schedule, self::SUNDAY, 0);
        self::assertSame($slots->modelKeys(), $this->publishedSlots($schedule)->modelKeys());
        $this->assertDatabaseCount('doctor_availabilities', 1);
        $this->assertDatabaseCount('doctor_slots', 6);
    }

    public function test_local_sunday_slots_can_start_on_utc_saturday_and_are_bookable_and_movable(): void
    {
        $schedule = $this->sundaySchedule([['start_time' => '05:00', 'end_time' => '07:00']]);
        $this->generate($schedule, self::SUNDAY, 2);
        [$source, $target] = $this->publishedSlots($schedule)->all();

        self::assertSame('2030-01-05T23:30:00+00:00', $source->starts_at->toIso8601String());
        self::assertSame('2030-01-06T00:30:00+00:00', $source->ends_at->toIso8601String());
        self::assertSame($source->ends_at->getTimestamp(), $target->starts_at->getTimestamp());

        $this->authenticate(User::factory()->create());
        $saturday = "/api/doctors/{$schedule->doctor_id}/slots?date=2030-01-05";
        $sunday = "/api/doctors/{$schedule->doctor_id}/slots?date=".self::SUNDAY;
        $this->getJson($saturday)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($sunday)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $source->getKey());
        $booking = $this->postJson('/api/appointments', ['doctor_slot_id' => $source->getKey()])->assertCreated();
        $this->getJson($sunday)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $target->getKey());

        $appointmentId = $booking->json('data.id');
        $this->postJson("/api/appointments/{$appointmentId}/reschedule", ['target_slot_id' => $target->getKey()])
            ->assertOk()
            ->assertJsonPath('data.booking_reference', $booking->json('data.booking_reference'))
            ->assertJsonPath('data.doctor_slot_id', $target->getKey());

        $this->getJson($sunday)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $source->getKey());
        $this->postJson("/api/appointments/{$appointmentId}/cancel", ['reason' => 'Plans changed.'])->assertOk();
        $this->getJson($sunday)
            ->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('data.1.id', $target->getKey());
    }

    public function test_closed_dates_and_slots_starting_now_or_in_the_past_are_skipped(): void
    {
        $this->travelTo(CarbonImmutable::parse('2030-01-06 05:30:00', 'UTC'));
        $schedule = $this->sundaySchedule([['start_time' => '10:00', 'end_time' => '13:00']]);
        $this->generate($schedule, self::SUNDAY, 1);
        $this->generate($schedule, '2030-01-07', 0);

        self::assertSame('06:30', $this->publishedSlots($schedule)->sole()->starts_at->format('H:i'));
        $this->assertDatabaseCount('doctor_availabilities', 1);
    }

    /** @param list<string> $expected */
    #[DataProvider('clockChanges')]
    public function test_missing_and_ambiguous_wall_clock_times_do_not_produce_slots(string $date, array $expected): void
    {
        $schedule = $this->sundaySchedule([['start_time' => '00:00', 'end_time' => '05:00']], 'America/New_York');
        $this->generate($schedule, $date, count($expected));

        self::assertSame($expected, $this->publishedSlots($schedule)->map(
            static fn (DoctorSlot $slot): string => $slot->starts_at->format('H:i'),
        )->all());
    }

    /** @return array<string, array{string, list<string>}> */
    public static function clockChanges(): array
    {
        return [
            'spring gap' => ['2030-03-10', ['05:00', '07:00', '08:00']],
            'autumn repeated hour' => ['2030-11-03', ['07:00', '08:00', '09:00']],
        ];
    }

    public function test_editing_weekly_breaks_withdraws_stale_slots_and_preserves_bookings_and_unchanged_slots(): void
    {
        $schedule = $this->sundaySchedule([['start_time' => '10:00', 'end_time' => '14:00']], 'UTC');
        $this->generate($schedule, self::SUNDAY, 4);
        [$first, $booked, $removed, $last] = $this->publishedSlots($schedule)->all();
        $patient = User::factory()->create();
        $this->authenticate($patient);
        $booking = $this->postJson('/api/appointments', ['doctor_slot_id' => $booked->getKey()])->assertCreated();
        $appointmentId = $booking->json('data.id');

        $this->authenticate($schedule->doctor);
        $this->putJson('/api/me/availability', [
            'timezone' => 'UTC',
            'days' => ['sunday' => [[
                'start_time' => '10:00',
                'end_time' => '14:00',
                'breaks' => [['start_time' => '11:00', 'end_time' => '13:00', 'label' => 'Lunch']],
            ]]],
        ])->assertOk();

        self::assertSame([$first->getKey(), $last->getKey()], $this->publishedSlots($schedule)->modelKeys());
        self::assertNotNull($booked->refresh()->withdrawn_at);
        self::assertNotNull($removed->refresh()->withdrawn_at);
        $this->assertDatabaseHas('notifications', ['type' => 'appointment-slot-withdrawn', 'notifiable_id' => $patient->id]);
        $this->assertDatabaseHas('slot_reservations', [
            'appointment_id' => $appointmentId,
            'doctor_slot_id' => $booked->getKey(),
        ]);

        $this->authenticate($patient);
        $this->postJson('/api/appointments', ['doctor_slot_id' => $removed->getKey()])->assertConflict();
        $this->postJson("/api/appointments/{$appointmentId}/cancel", ['reason' => 'Plans changed.'])->assertOk();

        $this->generate($schedule, self::SUNDAY, 0);
        self::assertSame([$first->getKey(), $last->getKey()], $this->publishedSlots($schedule)->modelKeys());
        $this->assertDatabaseCount('slot_reservations', 0);

        $this->authenticate($schedule->doctor);
        $this->putJson('/api/me/availability', [
            'timezone' => 'UTC',
            'days' => ['sunday' => [['start_time' => '10:00', 'end_time' => '14:00']]],
        ])->assertOk();
        $this->generate($schedule, self::SUNDAY, 2);
        $published = $this->publishedSlots($schedule);

        self::assertSame($first->getKey(), $published->first()->getKey());
        self::assertSame($last->getKey(), $published->last()->getKey());
        self::assertNotContains($booked->getKey(), $published->modelKeys());
        self::assertNotContains($removed->getKey(), $published->modelKeys());
    }

    public function test_manual_dated_hours_take_precedence_without_displacing_a_weekly_reservation(): void
    {
        $schedule = $this->sundaySchedule([['start_time' => '10:00', 'end_time' => '13:00']], 'UTC');
        $this->generate($schedule, self::SUNDAY, 3);
        $booked = $this->publishedSlots($schedule)->first();
        $patient = User::factory()->create();
        $this->authenticate($patient);
        $booking = $this->postJson('/api/appointments', ['doctor_slot_id' => $booked->getKey()])->assertCreated();
        $appointmentId = $booking->json('data.id');

        $this->authenticate($schedule->doctor);
        $this->putJson('/api/me/availability/dates/'.self::SUNDAY, [
            'start_time' => '10:00',
            'end_time' => '12:00',
            'slot_duration_minutes' => 60,
        ])->assertOk();

        $manualSlot = $this->publishedSlots($schedule)->sole();
        self::assertSame('11:00', $manualSlot->starts_at->format('H:i'));
        self::assertNull($manualSlot->availability->weekly_date);
        $this->assertDatabaseHas('slot_reservations', [
            'appointment_id' => $appointmentId,
            'doctor_slot_id' => $booked->getKey(),
        ]);
        $this->generate($schedule, self::SUNDAY, 0);

        $this->authenticate($patient);
        $this->postJson("/api/appointments/{$appointmentId}/cancel", ['reason' => 'Plans changed.'])->assertOk();
        $published = $this->publishedSlots($schedule);

        self::assertSame(['10:00', '11:00'], $published->map(
            static fn (DoctorSlot $slot): string => $slot->starts_at->format('H:i'),
        )->all());
        self::assertNotSame($booked->getKey(), $published->first()->getKey());
        self::assertSame($manualSlot->getKey(), $published->last()->getKey());
        self::assertNotNull($booked->refresh()->withdrawn_at);
    }

    #[DataProvider('weeklyReleases')]
    public function test_releasing_a_retired_weekly_slot_uses_the_current_schedule(string $action, bool $restoreHours): void
    {
        $hours = ['sunday' => [['start_time' => '10:00', 'end_time' => '14:00']]];
        $schedule = $this->sundaySchedule($hours['sunday'], 'UTC');
        $this->generate($schedule, self::SUNDAY, 4);
        [$first, $source, $target, $last] = $this->publishedSlots($schedule)->all();

        $patient = User::factory()->create();
        $this->authenticate($patient);
        $booking = $this->postJson('/api/appointments', ['doctor_slot_id' => $source->id])->assertCreated();
        $appointmentId = $booking->json('data.id');

        $this->authenticate($schedule->doctor);
        $withLunch = $hours;
        $withLunch['sunday'][0]['breaks'] = [['start_time' => '11:00', 'end_time' => '12:00']];
        $this->putJson('/api/me/availability', ['timezone' => 'UTC', 'days' => $withLunch])->assertOk();

        if ($restoreHours) {
            $this->putJson('/api/me/availability', ['timezone' => 'UTC', 'days' => $hours])->assertOk();
            $this->generate($schedule, self::SUNDAY, 0);
        }

        $this->authenticate($patient);
        if ($action === 'cancel') {
            $this->postJson("/api/appointments/{$appointmentId}/cancel", ['reason' => 'Plans changed.'])->assertOk();
            $this->assertDatabaseCount('slot_reservations', 0);
        } else {
            $this->postJson("/api/appointments/{$appointmentId}/reschedule", ['target_slot_id' => $target->id])
                ->assertOk()
                ->assertJsonPath('data.booking_reference', $booking->json('data.booking_reference'));
            $this->assertDatabaseHas('slot_reservations', ['appointment_id' => $appointmentId, 'doctor_slot_id' => $target->id]);
        }

        $published = $this->publishedSlots($schedule);
        self::assertSame([$first->id, $target->id, $last->id], $published->reject(
            static fn (DoctorSlot $slot): bool => $slot->starts_at->eq($source->starts_at),
        )->values()->modelKeys());

        $replacement = $published->first(static fn (DoctorSlot $slot): bool => $slot->starts_at->eq($source->starts_at));
        if ($restoreHours) {
            self::assertNotNull($replacement);
            self::assertNotSame($source->id, $replacement->id);
            self::assertTrue($replacement->ends_at->eq($source->ends_at));
        } else {
            self::assertNull($replacement);
        }

        self::assertNotNull($source->refresh()->withdrawn_at);
        $this->postJson('/api/appointments', ['doctor_slot_id' => $source->id])->assertConflict();
    }

    /** @return array<string, array{string, bool}> */
    public static function weeklyReleases(): array
    {
        return [
            'cancel with restored hours' => ['cancel', true],
            'reschedule with restored hours' => ['reschedule', true],
            'cancel during a break' => ['cancel', false],
            'reschedule during a break' => ['reschedule', false],
        ];
    }

    public function test_invalid_dates_and_accounts_without_a_doctor_schedule_do_not_publish_slots(): void
    {
        $schedule = DoctorWeeklyAvailability::factory()->create();
        $this->artisan('availability:generate-weekly-slots', [
            'doctor_id' => $schedule->doctor_id,
            'date' => '2030-02-30',
        ])->assertFailed();

        $doctor = User::factory()->doctor()->create();
        $patient = User::factory()->create();
        DoctorWeeklyAvailability::factory()->for($patient, 'doctor')->create();

        foreach ([$doctor, $patient] as $user) {
            $this->artisan('availability:generate-weekly-slots', [
                'doctor_id' => $user->getKey(),
                'date' => self::SUNDAY,
            ])->expectsOutput('No doctor with a weekly schedule was found for this ID.')->assertFailed();
        }

        $this->assertDatabaseCount('doctor_availabilities', 0);
        $this->assertDatabaseCount('doctor_slots', 0);
    }

    private function generate(DoctorWeeklyAvailability $schedule, string $date, int $count): void
    {
        $this->artisan('availability:generate-weekly-slots', [
            'doctor_id' => $schedule->doctor_id,
            'date' => $date,
        ])->expectsOutput("Published {$count} new slot(s).")->assertSuccessful();
    }

    /** @return Collection<int, DoctorSlot> */
    private function publishedSlots(DoctorWeeklyAvailability $schedule): Collection
    {
        return DoctorSlot::query()
            ->where('doctor_id', $schedule->doctor_id)
            ->whereNull('withdrawn_at')
            ->orderBy('starts_at')
            ->get();
    }

    /** @param list<array<string, mixed>> $windows */
    private function sundaySchedule(array $windows, string $timezone = 'Asia/Kolkata'): DoctorWeeklyAvailability
    {
        return DoctorWeeklyAvailability::factory()->create([
            'timezone' => $timezone,
            'days' => ['sunday' => $windows],
        ]);
    }

    private function authenticate(User $user): void
    {
        Auth::forgetGuards();
        $this->withToken($user->createToken('slot-generation')->plainTextToken);
    }
}

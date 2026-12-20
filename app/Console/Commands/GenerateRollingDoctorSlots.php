<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\DoctorAvailabilityService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Throwable;

#[Signature('availability:generate-rolling-slots')]
#[Description('Publish weekly doctor slots for the rolling local-date window')]
final class GenerateRollingDoctorSlots extends Command
{
    public function handle(DoctorAvailabilityService $availability): int
    {
        $windowDays = config('availability.rolling_window_days');

        if (is_string($windowDays)) {
            $windowDays = filter_var($windowDays, FILTER_VALIDATE_INT);
        }

        if (!is_int($windowDays) || $windowDays < 1) {
            $this->error('The rolling slot window must be a positive integer.');

            return self::FAILURE;
        }

        $doctors = User::query()->where('role', UserRole::Doctor)->whereHas('weeklyAvailability')
            ->select('id')->lazyById();
        $published = 0;
        $hasFailures = false;

        foreach ($doctors as $doctor) {
            $doctorId = $doctor->getKey();

            try {
                $published += $availability->generateWeeklyWindow($doctorId, $windowDays);
            } catch (ModelNotFoundException) {
                continue;
            } catch (Throwable $exception) {
                report($exception);
                $this->error("Could not generate slots for doctor {$doctorId}.");
                $hasFailures = true;
            }
        }

        $this->info("Published {$published} new slot(s).");

        return $hasFailures ? self::FAILURE : self::SUCCESS;
    }
}

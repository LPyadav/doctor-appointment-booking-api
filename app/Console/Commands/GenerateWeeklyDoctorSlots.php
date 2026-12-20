<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\DoctorAvailabilityService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Validator;

#[Signature('availability:generate-weekly-slots {doctor_id : Doctor ID} {date : Doctor-local date (YYYY-MM-DD)}')]
#[Description('Publish bookable slots from the doctor weekly schedule for one local date')]
final class GenerateWeeklyDoctorSlots extends Command
{
    public function handle(DoctorAvailabilityService $availability): int
    {
        $validator = Validator::make($this->arguments(), [
            'doctor_id' => ['required', 'integer', 'min:1'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);

        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        try {
            $created = $availability->generateWeeklyDate(
                (int) $validator->validated()['doctor_id'],
                $validator->validated()['date'],
            );
        } catch (ModelNotFoundException) {
            $this->error('No doctor with a weekly schedule was found for this ID.');

            return self::FAILURE;
        }

        $this->info("Published {$created} new slot(s).");

        return self::SUCCESS;
    }
}

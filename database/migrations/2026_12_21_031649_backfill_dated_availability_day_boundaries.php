<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('doctor_availabilities')
            ->whereNull('weekly_date')
            ->whereNull('manual_day_starts_at')
            ->select(['id', 'starts_at', 'ends_at'])
            ->eachById(static function (object $window): void {
                $dayEnd = CarbonImmutable::parse($window->ends_at, 'UTC')
                    ->subSecond()->startOfDay()->addDay();
                DB::table('doctor_availabilities')->where('id', $window->id)
                    ->whereNull('manual_day_starts_at')
                    ->update([
                        'manual_day_starts_at' => CarbonImmutable::parse($window->starts_at, 'UTC')->startOfDay(),
                        'manual_day_ends_at' => min($dayEnd, CarbonImmutable::parse('9999-12-31 23:59:59', 'UTC')),
                    ]);
            });
    }

    /** The previous schema already accepts populated boundaries. */
    public function down(): void
    {
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('doctor_slots', function (Blueprint $table): void {
            $table->dateTime('withdrawn_at')->nullable();
            $table->dateTime('published_starts_at')
                ->nullable()
                ->virtualAs('case when withdrawn_at is null then starts_at else null end');
            $table->unique(['doctor_id', 'published_starts_at']);
            $table->index(['doctor_id', 'starts_at']);
        });

        Schema::table('doctor_slots', function (Blueprint $table): void {
            $table->dropUnique(['doctor_id', 'starts_at']);
        });
    }

    public function down(): void
    {
        // Restore the original constraint before removing publication data.
        Schema::table('doctor_slots', function (Blueprint $table): void {
            $table->unique(['doctor_id', 'starts_at']);
        });

        DB::unprepared('DROP TRIGGER IF EXISTS guard_legacy_slot_publication');

        Schema::table('doctor_slots', function (Blueprint $table): void {
            $table->dropUnique(['doctor_id', 'published_starts_at']);
            $table->dropIndex(['doctor_id', 'starts_at']);
        });

        Schema::table('doctor_slots', function (Blueprint $table): void {
            $table->dropColumn(['published_starts_at', 'withdrawn_at']);
        });
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table): void {
            $table->enum('booked_for', ['self', 'other'])->default('self');
            $table->string('attendee_name', 120)->nullable();
            $table->enum('attendee_relationship', ['family_member', 'friend'])->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('appointments')->where('booked_for', 'other')->exists()) {
            throw new RuntimeException('Cannot roll back booking attendee details while bookings for other people exist.');
        }

        Schema::table('appointments', function (Blueprint $table): void {
            $table->dropColumn(['booked_for', 'attendee_name', 'attendee_relationship']);
        });
    }
};

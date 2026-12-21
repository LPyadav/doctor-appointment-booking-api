<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('walk_in_doctor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('walk_in_contact_email')->nullable();
        });

        Schema::table('appointments', function (Blueprint $table): void {
            $table->foreignId('booked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('appointments', static function (Blueprint $table): void {
            $table->dropConstrainedForeignId('booked_by_user_id');
        });

        Schema::table('users', static function (Blueprint $table): void {
            $table->dropConstrainedForeignId('walk_in_doctor_id');
            $table->dropColumn('walk_in_contact_email');
        });
    }
};

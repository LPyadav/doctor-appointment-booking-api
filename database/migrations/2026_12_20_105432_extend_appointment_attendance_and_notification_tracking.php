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
            $table->enum('status', ['scheduled', 'cancelled', 'completed', 'no_show'])->default('scheduled')->change();
            $table->unsignedInteger('notification_version')->default(0);
        });

        Schema::table('notifications', function (Blueprint $table): void {
            $table->timestamp('email_processed_at')->nullable();
            $table->timestamp('email_retry_at')->nullable();
            $table->unsignedTinyInteger('email_delivery_failures')->default(0);
        });
    }

    public function down(): void
    {
        if (DB::table('appointments')->whereIn('status', ['completed', 'no_show'])->exists()) {
            throw new RuntimeException('Cannot drop recorded attendance from existing appointments.');
        }

        Schema::table('appointments', function (Blueprint $table): void {
            $table->enum('status', ['scheduled', 'cancelled'])->default('scheduled')->change();
            $table->dropColumn('notification_version');
        });
        Schema::table('notifications', function (Blueprint $table): void {
            $table->dropColumn(['email_processed_at', 'email_retry_at', 'email_delivery_failures']);
        });
    }
};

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
        Schema::table('notifications', function (Blueprint $table): void {
            $table->uuid('email_claim_token')->nullable();
            $table->timestamp('email_claim_expires_at')->nullable();
            $table->index('email_claim_expires_at', 'notifications_email_claim_expiry_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table): void {
            $table->dropIndex('notifications_email_claim_expiry_index');
            $table->dropColumn(['email_claim_token', 'email_claim_expires_at']);
        });
    }
};

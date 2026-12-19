<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table): void {
            $table->boolean('email_dispatch_pending')->default(false);
            $table->index(['type', 'email_dispatch_pending', 'created_at', 'id'], 'notifications_pending_email_index');
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table): void {
            $table->dropIndex('notifications_pending_email_index');
            $table->dropColumn('email_dispatch_pending');
        });
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('appointments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('patient_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('doctor_slot_id')->constrained()->restrictOnDelete();
            $table->ulid('booking_reference')->unique();
            $table->enum('status', ['scheduled', 'cancelled'])->default('scheduled');
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancellation_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['patient_id', 'created_at']);
            $table->unique(['id', 'doctor_slot_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointments');
    }
};

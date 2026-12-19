<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('doctor_slots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('doctor_availability_id');
            $table->foreignId('doctor_id');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->timestamps();

            $table->unique(['doctor_id', 'starts_at']);
            $table->foreign(['doctor_availability_id', 'doctor_id'])
                ->references(['id', 'doctor_id'])
                ->on('doctor_availabilities')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doctor_slots');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->enum('role', ['doctor', 'patient', 'receptionist'])->default('patient')->change();
        });

        Schema::create('doctor_receptionists', function (Blueprint $table): void {
            $table->foreignId('doctor_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('receptionist_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['doctor_id', 'receptionist_id']);
            $table->index('receptionist_id');
        });
    }

    public function down(): void
    {
        if (DB::table('users')->where('role', 'receptionist')->exists()) {
            throw new RuntimeException('Cannot roll back receptionist access while receptionist accounts exist.');
        }

        Schema::dropIfExists('doctor_receptionists');

        Schema::table('users', function (Blueprint $table): void {
            $table->enum('role', ['doctor', 'patient'])->default('patient')->change();
        });
    }
};

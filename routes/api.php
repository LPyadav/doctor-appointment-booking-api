<?php

declare(strict_types=1);

use App\Http\Controllers\AppointmentController;
use App\Http\Controllers\AuthenticatedUserController;
use App\Http\Controllers\AuthTokenController;
use App\Http\Controllers\DoctorAvailabilityController;
use App\Http\Controllers\DoctorSlotController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthTokenController::class, 'store'])
    ->middleware('throttle:login')
    ->name('login');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/me', AuthenticatedUserController::class)->name('me');
    Route::post('/logout', [AuthTokenController::class, 'destroy'])->name('logout');
    Route::put('/me/availability/dates/{date}', [DoctorAvailabilityController::class, 'update'])
        ->name('me.availability.dates.update');
    Route::get('/doctors/{doctor}/slots', [DoctorSlotController::class, 'index'])
        ->whereNumber('doctor')
        ->name('doctors.slots.index');
    Route::post('/appointments', [AppointmentController::class, 'store'])->name('appointments.store');
    Route::post('/appointments/{appointment}/cancel', [AppointmentController::class, 'cancel'])
        ->whereNumber('appointment')
        ->name('appointments.cancel');
    Route::post('/appointments/{appointment}/reschedule', [AppointmentController::class, 'reschedule'])
        ->whereNumber('appointment')
        ->name('appointments.reschedule');
});

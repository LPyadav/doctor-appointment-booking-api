<?php

declare(strict_types=1);

use App\Http\Controllers\AppointmentController;
use App\Http\Controllers\AuthenticatedUserController;
use App\Http\Controllers\AuthTokenController;
use App\Http\Controllers\DoctorAvailabilityController;
use App\Http\Controllers\DoctorSlotController;
use App\Models\DoctorAvailabilityClosure;
use App\Models\DoctorWeeklyAvailability;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthTokenController::class, 'store'])
    ->middleware('throttle:login')
    ->name('login');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/me', AuthenticatedUserController::class)->name('me');
    Route::post('/logout', [AuthTokenController::class, 'destroy'])->name('logout');
    Route::get('/me/availability', [DoctorAvailabilityController::class, 'showWeekly'])
        ->can('manage', DoctorWeeklyAvailability::class)
        ->name('me.availability.show');
    Route::put('/me/availability', [DoctorAvailabilityController::class, 'updateWeekly'])
        ->name('me.availability.update');
    Route::put('/me/availability/dates/{date}', [DoctorAvailabilityController::class, 'update'])
        ->name('me.availability.dates.update');
    Route::get('/me/availability/closures', [DoctorAvailabilityController::class, 'listClosures'])
        ->can('manage', DoctorAvailabilityClosure::class)
        ->name('me.availability.closures.index');
    Route::put('/me/availability/closures/{date}', [DoctorAvailabilityController::class, 'closeDate'])
        ->name('me.availability.closures.update');
    Route::delete('/me/availability/closures/{date}', [DoctorAvailabilityController::class, 'reopenDate'])
        ->name('me.availability.closures.destroy');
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

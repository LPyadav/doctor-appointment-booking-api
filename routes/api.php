<?php

declare(strict_types=1);

use App\Http\Controllers\AppointmentController;
use App\Http\Controllers\AuthenticatedUserController;
use App\Http\Controllers\AuthTokenController;
use App\Http\Controllers\DoctorAvailabilityController;
use App\Http\Controllers\DoctorDirectoryController;
use App\Http\Controllers\DoctorPatientController;
use App\Http\Controllers\DoctorReceptionistController;
use App\Http\Controllers\DoctorSlotController;
use App\Models\DoctorAvailabilityClosure;
use App\Models\DoctorWeeklyAvailability;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthTokenController::class, 'store'])
    ->middleware('throttle:login')
    ->name('login');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/me', AuthenticatedUserController::class)->name('me');
    Route::post('/logout', [AuthTokenController::class, 'destroy'])->name('logout');
    Route::get('/me/receptionists', [DoctorReceptionistController::class, 'index'])
        ->can('manageReceptionists', User::class)
        ->name('me.receptionists.index');
    Route::put('/me/receptionists/{receptionist}', [DoctorReceptionistController::class, 'grant'])
        ->whereNumber('receptionist')
        ->can('manageReceptionists', User::class)
        ->name('me.receptionists.update');
    Route::delete('/me/receptionists/{receptionist}', [DoctorReceptionistController::class, 'revoke'])
        ->whereNumber('receptionist')
        ->can('manageReceptionists', User::class)
        ->name('me.receptionists.destroy');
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
    Route::get('/doctors', [DoctorDirectoryController::class, 'index'])->name('doctors.index');
    Route::get('/doctors/{doctor}/slots', [DoctorSlotController::class, 'index'])
        ->whereNumber('doctor')
        ->name('doctors.slots.index');
    Route::get('/doctors/{doctor}/patients', [DoctorPatientController::class, 'index'])
        ->whereNumber('doctor')
        ->name('doctors.patients.index');
    Route::post('/doctors/{doctor}/patients', [DoctorPatientController::class, 'store'])
        ->whereNumber('doctor')
        ->name('doctors.patients.store');
    Route::get('/appointments', [AppointmentController::class, 'index'])
        ->name('appointments.index');
    Route::get('/appointments/{appointment}', [AppointmentController::class, 'show'])
        ->whereNumber('appointment')
        ->name('appointments.show');
    Route::post('/appointments', [AppointmentController::class, 'store'])
        ->middleware('throttle:appointment-booking')
        ->name('appointments.store');
    Route::post('/appointments/{appointment}/cancel', [AppointmentController::class, 'cancel'])
        ->whereNumber('appointment')
        ->name('appointments.cancel');
    Route::post('/appointments/{appointment}/reschedule', [AppointmentController::class, 'reschedule'])
        ->whereNumber('appointment')
        ->name('appointments.reschedule');
    Route::patch('/appointments/{appointment}/attendance', [AppointmentController::class, 'recordAttendance'])
        ->whereNumber('appointment')
        ->name('appointments.attendance');
});

<?php

declare(strict_types=1);

use App\Http\Controllers\AuthenticatedUserController;
use App\Http\Controllers\AuthTokenController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthTokenController::class, 'store'])
    ->middleware('throttle:login')
    ->name('login');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/me', AuthenticatedUserController::class)->name('me');
    Route::post('/logout', [AuthTokenController::class, 'destroy'])->name('logout');
});

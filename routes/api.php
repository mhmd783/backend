<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureUser;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\WorkController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\AuthUserController;
use App\Http\Controllers\Api\CategoryController;

// Public Auth routes
Route::post('/register', [AuthUserController::class, 'register']);
Route::post('/login', [AuthUserController::class, 'login']);
Route::post('/verify-otp', [AuthUserController::class, 'verifyOTP']);
Route::post('/forget-password', [AuthUserController::class, 'forgetPassword']);
Route::post('/reset-password', [AuthUserController::class, 'changePassword']);
Route::post('/resend-code', [AuthUserController::class, 'resendCode']);

// Public categories fallback
Route::get('/categories', [CategoryController::class, 'index']);

// Public device status polling check (used by ESP firmware HTTP polling)
Route::get('/devices/check/{device_number}', [DeviceController::class, 'check']);

// Protected User routes
Route::middleware(EnsureUser::class)->group(function (): void {
    // -----------------------Auth----------------------------
    Route::get('/profile', [AuthUserController::class, 'profile']);
    Route::put('/profile', [AuthUserController::class, 'updateProfile']);
    Route::post('/logout', [AuthUserController::class, 'logout']);

    // -----------------------Devices----------------------------
    Route::get('/devices', [DeviceController::class, 'index']);
    Route::get('/devices/{device}', [DeviceController::class, 'show']);
    Route::post('/devices', [DeviceController::class, 'store']);
    Route::put('/devices/{device}/toggle', [DeviceController::class, 'toggle']);
    Route::put('/devices/{device}', [DeviceController::class, 'update']);
    Route::delete('/devices/{device}', [DeviceController::class, 'destroy']);

    // -----------------------Works & Analytics----------------------------
    Route::get('/works', [WorkController::class, 'index']);
});

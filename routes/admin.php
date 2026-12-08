<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureAdmin;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\WorkController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\AuthAdminController;

Route::post('/register', [AuthAdminController::class, 'register']);
Route::post('/login', [AuthAdminController::class, 'login']);
Route::post('/verify-otp', [AuthAdminController::class, 'verifyOTP']);
Route::post('/forget-password', [AuthAdminController::class, 'forgetPassword']);
Route::post('/reset-password', [AuthAdminController::class, 'changePassword']);
Route::post('/resend-code', [AuthAdminController::class, 'resendCode']);

Route::middleware(EnsureAdmin::class)->group(function (): void {
    // -----------------------Auth----------------------------
    Route::get('/profile', [AuthAdminController::class, 'profile']);
    Route::put('/profile', [AuthAdminController::class, 'updateProfile']);
    Route::post('/logout', [AuthAdminController::class, 'logout']);

    // -----------------------Categories----------------------------
    Route::apiResource('categories', CategoryController::class);

    // -----------------------Devices----------------------------
    Route::get('devices', [DeviceController::class, 'allDevices']);

    Route::post('devices', [DeviceController::class, 'store']);

});

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UserRegisterRequest;
use App\Http\Requests\UserUpdateRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\AuthService;
use App\Trait\ApiResponse;
use Illuminate\Http\Request;

final class AuthUserController extends Controller
{
    protected $authService;

    public function __construct(AuthService $authService)
    {
        $this->authService = $authService;
    }

    public function register(UserRegisterRequest $request)
    {
        $user = $this->authService->register(User::class, $request->validated());

        return ApiResponse::sendResponse('User registered successfully', new UserResource($user));
    }

    public function login(Request $request)
    {
        $user = $this->authService->login(User::class, $request->all());

        return ApiResponse::sendResponse('User login successful', new UserResource($user));
    }

    public function verifyOTP(Request $request)
    {
        $identifier = $request->email ?? $request->phone;
        $this->authService->verifyOtp(User::class, $identifier, (string) $request->otp);

        return ApiResponse::sendResponse('email verified successfully.');
    }

    public function forgetPassword(Request $request)
    {
        $identifier = $request->email ?? $request->phone;
        $user = $this->authService->forgetPassword(User::class, $identifier);

        return ApiResponse::sendResponse('OTP sent successfully.');
    }

    public function changePassword(Request $request)
    {
        $identifier = $request->email ?? $request->phone;
        $this->authService->changePassword(User::class, $identifier, (string) $request->password);

        return ApiResponse::sendResponse('password updated.');
    }

    public function logout(Request $request)
    {
        $this->authService->logout($request->user());

        return ApiResponse::sendResponse('logout successful');
    }

    public function profile(Request $request)
    {
        $user = $this->authService->profile($request->user());

        return ApiResponse::sendResponse('profile retrieved successfully', new UserResource($user));
    }

    public function updateProfile(UserUpdateRequest $request)
    {
        $this->authService->updateProfile($request->user(), $request->all());

        return ApiResponse::sendResponse('Profile updated successfully');
    }

    public function resendCode(Request $request)
    {
        $identifier = $request->email ?? $request->phone;
        $user = $this->authService->resendCode(User::class, $identifier);

        return ApiResponse::sendResponse('OTP sent successfully.');
    }
}

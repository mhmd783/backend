<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdminRegisterRequest;
use App\Http\Resources\AdminResource;
use App\Mail\AuthMail;
use App\Models\Admin;
use App\Services\AuthService;
use App\Trait\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

final class AuthAdminController extends Controller
{
    protected $authService;

    public function __construct(AuthService $authService)
    {
        $this->authService = $authService;
    }

    public function register(AdminRegisterRequest $request)
    {
        $this->authService->register(Admin::class, $request->validated());

        return ApiResponse::sendResponse('Admin registered successfully');
    }

    public function login(Request $request)
    {
        $user = $this->authService->login(Admin::class, $request->all());

        return ApiResponse::sendResponse('Admin login successful', new AdminResource($user));
    }

    public function verifyOTP(Request $request)
    {
        $this->authService->verifyOtp(Admin::class, $request->email, $request->otp);

        return ApiResponse::sendResponse('email verified successfully.');
    }

    public function forgetPassword(Request $request)
    {
        $user = $this->authService->forgetPassword(Admin::class, $request->email);

        return ApiResponse::sendResponse('OTP sent successfully.', ['OTP' => $user->otp]);
    }

    public function changePassword(Request $request)
    {
        $this->authService->changePassword(Admin::class, $request->email, $request->password);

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

        return ApiResponse::sendResponse('profile retrieved successfully', new AdminResource($user));
    }

    public function updateProfile(Request $request)
    {
        $user = $this->authService->updateProfile($request->user(), $request->all());

        return ApiResponse::sendResponse('Profile updated successfully', new AdminResource($user));
    }

    public function resendCode(Request $request)
    {
        $request->validate([
            'email' => [
                'required',
                'email',
            ],
        ]);
        $user = $this->authService->resendCode(Admin::class, $request->email);

        // Mail::to($user->email)->send(new AuthMail($user->otp));
        return ApiResponse::sendResponse('OTP sent successfully.', ['OTP' => $user->otp]);
    }
}

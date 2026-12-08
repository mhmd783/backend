<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Admin;
use App\Models\User;
use App\Trait\ApiResponse;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

final class AuthService
{
    private function findUser(string $modelClass, ?string $identifier, bool $mustBeVerified = false)
    {
        $clean = trim((string) $identifier);

        $query = $modelClass::where(function ($q) use ($clean) {
            $q->where('email', $clean)
              ->orWhere('phone', $clean);
        });

        if ($mustBeVerified && User::class === $modelClass) {
            $query->where('is_verify', true);
        }

        $user = $query->first();

        if (!$user) {
            throw new HttpResponseException(ApiResponse::errorResponse('User not found.'));
        }

        return $user;
    }

    private function generateOtp(): int
    {
        return random_int(100000, 999999);
    }

    public function register(string $modelClass, array $data)
    {
        $cleanEmail = trim($data['email']);
        $cleanPhone = isset($data['phone']) ? trim($data['phone']) : null;

        $user = $modelClass::where('email', $cleanEmail)->first();
        $otp = $this->generateOtp();

        if ($user) {
            if (property_exists($user, 'is_verify') && $user->is_verify) {
                throw new HttpResponseException(ApiResponse::errorResponse('User already registered and verified.'));
            }
            $user->update([
                'otp' => $otp,
                'password' => Hash::make($data['password']),
            ]);

            Log::info("OTP for {$user->email}: {$otp}");
            return $user;
        }

        $data['email'] = $cleanEmail;
        if ($cleanPhone) {
            $data['phone'] = $cleanPhone;
        }
        $data['password'] = Hash::make($data['password']);
        $data['otp'] = $otp;

        $user = $modelClass::create($data);
        Log::info("OTP for new user {$user->email}: {$otp}");

        return $user;
    }

    public function login(string $modelClass, array $data)
    {
        $identifier = $data['email'] ?? ($data['phone'] ?? '');
        $user = $this->findUser($modelClass, $identifier);

        if (!Hash::check($data['password'], $user->password)) {
            throw new HttpResponseException(ApiResponse::errorResponse('Invalid credentials.'));
        }

        if (!$user->is_verify && User::class === $modelClass) {
            // Include user resource so app can navigate to OTP screen with their info
            throw new HttpResponseException(ApiResponse::errorResponse('Account not verified.', 403));
        }

        $user->tokens()->delete();
        $user->token = $user->createToken('Bearer', ['app:all'])->plainTextToken;

        return $user;
    }

    public function logout($user)
    {
        if ($user && $user->currentAccessToken()) {
            $user->currentAccessToken()->delete();
        }

        return $user;
    }

    public function verifyOtp(string $modelClass, ?string $identifier, string $otp)
    {
        $user = $this->findUser($modelClass, $identifier);
        if ((string) $user->otp !== trim((string) $otp)) {
            throw new HttpResponseException(ApiResponse::errorResponse('Invalid OTP.'));
        }
        $user->update(['is_verify' => true]);

        return $user;
    }

    public function changePassword(string $modelClass, ?string $identifier, string $password)
    {
        $user = $this->findUser($modelClass, $identifier);
        $user->update(['password' => Hash::make($password)]);

        return $user;
    }

    public function forgetPassword(string $modelClass, ?string $identifier)
    {
        $user = $this->findUser($modelClass, $identifier, User::class === $modelClass);
        $otp = $this->generateOtp();
        $user->update(['otp' => $otp]);

        Log::info("Reset OTP for {$user->email}: {$otp}");
        return $user;
    }

    public function profile($user)
    {
        return $user;
    }

    public function updateProfile($user, array $data)
    {
        // Handle image upload
        if (!empty($data['image'])) {
            if (!empty($user->image)) {
                UploadFileService::delete($user->image);
            }

            $path = $user instanceof Admin
                ? 'uploads/images/admin'
                : 'uploads/images/users';

            $data['image'] = UploadFileService::store($data['image'], $path);
        } else {
            unset($data['image']);
        }

        // Handle password update
        if (!empty($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        } else {
            unset($data['password']);
        }

        $user->update($data);

        return $user;
    }

    public function resendCode(string $modelClass, ?string $identifier)
    {
        $user = $this->findUser($modelClass, $identifier);
        $otp = $this->generateOtp();
        $user->update(['otp' => $otp]);

        Log::info("Resend OTP for {$user->email}: {$otp}");
        return $user;
    }
}

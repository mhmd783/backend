<?php

declare(strict_types=1);

namespace App\Rules;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

final class ValidatePasswordUpdate implements ValidationRule
{
    private string $guard;

    public function __construct(string $guard)
    {
        $this->guard = $guard;
    }

    /**
     * Run the validation rule.
     *
     * @param \Closure(string, ?string=): \Illuminate\Translation\PotentiallyTranslatedString $fail
     */
    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        $user = $this->getUser($fail);
        if (!$user) {
            return;
        }

        if ('current_password' === $attribute) {
            $this->validateCurrentPassword($value, $user, $fail);
        }

        if ('password' === $attribute) {
            $this->validateNewPassword($value, $user, $fail);
        }
    }

    private function getUser(\Closure $fail)
    {
        $user = Auth::guard($this->guard)->user();
        if (!$user) {
            $fail('User is not authenticated.');
        }

        return $user;
    }

    private function validateCurrentPassword($value, $user, \Closure $fail): void
    {
        if (!is_string($value)) {
            $fail('The current password must be a string.');

            return;
        }

        if (!Hash::check($value, $user->password)) {
            $fail('The current password is incorrect.');
        }

        if (!request()->password) {
            $fail('The new password field is required when changing the password.');
        }
    }

    private function validateNewPassword($value, $user, \Closure $fail): void
    {
        if (!is_string($value)) {
            $fail('The password must be a string.');

            return;
        }

        if (strlen($value) < 8) {
            $fail('The password must be at least 8 characters.');

            return;
        }

        if ($value !== request()->password_confirmation) {
            $fail('The password confirmation does not match.');

            return;
        }

        if (!request()->current_password || !Hash::check(request()->current_password, $user->password)) {
            $fail('The current password is required and must be correct when updating the password.');
        }
    }
}

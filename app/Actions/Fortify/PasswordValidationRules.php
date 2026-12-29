<?php

namespace App\Actions\Fortify;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

trait PasswordValidationRules
{
    /**
     * Get the validation rules used to validate passwords.
     *
     * @return array<int, Rule|array<mixed>|string>
     */
    protected function passwordRules(?User $user = null): array
    {
        return ['required', 'string', Password::default(), 'confirmed', function (string $attribute, mixed $value, Closure $fail) use ($user): void {
            if ($user !== null && Str::lower(trim((string) $value)) === Str::lower(trim((string) $user->email))) {
                $fail(__('Choose a password that is not your email address.'));
            }
        }];
    }
}

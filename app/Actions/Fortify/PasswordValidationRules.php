<?php

namespace App\Actions\Fortify;

use Closure;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Validation\Rules\Password;

trait PasswordValidationRules
{
    /**
     * Get the validation rules used to validate passwords.
     *
     * @param  string|null  $email  the account's email, which may never be its password
     * @return array<int, Rule|array<mixed>|string|Closure>
     */
    protected function passwordRules(?string $email = null): array
    {
        $rules = ['required', 'string', Password::default(), 'confirmed'];

        if (filled($email)) {
            $rules[] = function (string $attribute, mixed $value, Closure $fail) use ($email): void {
                if (is_string($value) && mb_strtolower(trim($value)) === mb_strtolower(trim($email))) {
                    $fail('Your password cannot be the same as your email.');
                }
            };
        }

        return $rules;
    }
}

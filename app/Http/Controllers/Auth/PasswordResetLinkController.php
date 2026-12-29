<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController as FortifyPasswordResetLinkController;
use Laravel\Fortify\Http\Requests\SendPasswordResetLinkRequest;

/**
 * Fortify's reset link, limited per address whoever asks, so nobody can fill
 * someone's inbox. The answer is always the same, so it never says which
 * emails have an account.
 */
class PasswordResetLinkController extends FortifyPasswordResetLinkController
{
    /** Made up for accounts with no email. Nobody here reads its mail, so a link sent there could reach a stranger. */
    private const PLACEHOLDER_DOMAIN = '@texasrenter.com';

    private const PER_HOUR = 3;

    private const PER_DAY = 5;

    public function store(SendPasswordResetLinkRequest $request): Responsable
    {
        $email = Str::lower(trim((string) $request->input('email')));
        $key = 'reset-email:'.hash('sha256', $email);
        $user = User::query()->where('email', $email)->first();

        // The database also matches accented spellings, which would each get
        // their own limit. Checked before asking for a link, because making a
        // new one stops the last one from working.
        if ($user !== null
            && Str::lower(trim((string) $user->email)) === $email
            && ! Str::endsWith($email, self::PLACEHOLDER_DOMAIN)
            && ! RateLimiter::tooManyAttempts("{$key}:hour", self::PER_HOUR)
            && ! RateLimiter::tooManyAttempts("{$key}:day", self::PER_DAY)
            && $this->broker()->sendResetLink(['email' => $email]) === Password::RESET_LINK_SENT) {
            RateLimiter::hit("{$key}:hour", 3600);
            RateLimiter::hit("{$key}:day", 86400);
        }

        return app(SuccessfulPasswordResetLinkRequestResponse::class, ['status' => Password::RESET_LINK_SENT]);
    }
}

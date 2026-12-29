<?php

namespace App\Services\Security;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Slows down guessing one account's password from many networks, which the
 * sign-in limit per email and address never notices.
 *
 * Past the limit, sign-ins to that email are refused, right or wrong, except
 * from a network its owner has used. So nobody can shut a client out by
 * guessing badly: they still get in from where they usually are, or by
 * resetting the password from where they are now.
 *
 * Emails with no account are counted too, so the answer never says which is which.
 */
class PasswordGuessLimit
{
    /** Wrong passwords for one email in an hour, from anywhere. */
    public const PER_HOUR = 10;

    /** Wrong passwords for one email in a day, from anywhere. */
    public const PER_DAY = 30;

    public const MESSAGE = 'Too many wrong passwords for this email. Reset your password, or try again later.';

    /** How long a network someone signed in from counts as theirs. */
    private const FAMILIAR_DAYS = 90;

    public function recordFailure(string $email): void
    {
        RateLimiter::hit($this->key($email, 'hour'), 3600);
        RateLimiter::hit($this->key($email, 'day'), 86400);
    }

    /**
     * Whether to refuse a sign-in without looking at the password.
     */
    public function refuses(Request $request, string $email): bool
    {
        $reached = RateLimiter::tooManyAttempts($this->key($email, 'hour'), self::PER_HOUR)
            || RateLimiter::tooManyAttempts($this->key($email, 'day'), self::PER_DAY);

        return $reached && ! Cache::has($this->networkKey($email, $request->ip()));
    }

    /**
     * Count this network as the owner's: they signed in from it.
     */
    public function rememberSignIn(string $email, ?string $ip): void
    {
        Cache::put($this->networkKey($email, $ip), true, now()->addDays(self::FAMILIAR_DAYS));
    }

    /**
     * Count this network as the owner's for a day: they proved the mailbox from it.
     */
    public function trust(string $email, ?string $ip): void
    {
        Cache::add($this->networkKey($email, $ip), true, now()->addDay());
    }

    private function networkKey(string $email, ?string $ip): string
    {
        return $this->key($email, 'network:'.$ip);
    }

    private function key(string $email, string $suffix): string
    {
        return 'password-guesses:'.hash('sha256', Str::lower(trim($email))).":{$suffix}";
    }
}

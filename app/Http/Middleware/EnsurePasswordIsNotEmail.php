<?php

namespace App\Http\Middleware;

use App\PortalSso\StaffAccounts;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Accounts are created with the email as the password. Whoever is still signed in with
 * it can open nothing but the "set a new password" page (and log out) until it changes.
 * Staff who sign in through the TR Staff Portal never type a password here, so they are
 * left alone.
 */
class EnsurePasswordIsNotEmail
{
    /** Session key holding the password hash that was last found to be fine. */
    public const CLEARED_KEY = 'password_not_email_for';

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();

        if (
            $user === null
            || $request->routeIs('password.change', 'password.change.update', 'logout')
            || $request->session()->has('portal.refresh_token')
            || StaffAccounts::mustUsePortal($user)
        ) {
            return $next($request);
        }

        // Checking a password is slow on purpose, so a clean result is kept for the session
        // and only re-checked when the stored password changes.
        $fingerprint = hash('sha256', (string) $user->getAuthPassword());

        if ($request->session()->get(self::CLEARED_KEY) === $fingerprint) {
            return $next($request);
        }

        if (! $user->passwordIsTheirEmail()) {
            $request->session()->put(self::CLEARED_KEY, $fingerprint);

            return $next($request);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => 'Set a new password to continue.'], 403);
        }

        return redirect()->route('password.change');
    }
}

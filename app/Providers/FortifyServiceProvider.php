<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Models\User;
use App\PortalSso\StaffAccounts;
use App\Services\Security\PasswordGuessLimit;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController as FortifyPasswordResetLinkController;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(FortifyPasswordResetLinkController::class, PasswordResetLinkController::class);

        $this->app->singleton(LoginResponseContract::class, function () {
            return new class implements LoginResponseContract
            {
                public function toResponse($request)
                {
                    $user = auth()->user();

                    // Redirect accounting users to waiting on payments page
                    if ($user->hasRole('accounting')) {
                        return redirect()->route('work_orders.waiting_on_payment');
                    }

                    // Default redirect for other users
                    return redirect()->intended(config('fortify.home'));
                }
            };
        });

        // Staff who signed in through the TR Staff Portal go back to its app list.
        $this->app->singleton(LogoutResponseContract::class, function () {
            return new class implements LogoutResponseContract
            {
                public function toResponse($request)
                {
                    if ($request->attributes->get('portal_session')) {
                        return redirect()->away(config('portal.issuer').'/dashboard');
                    }

                    return $request->wantsJson() ? new JsonResponse('', 204) : redirect(Fortify::redirects('logout', '/'));
                }
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        // While the TR Staff Portal is on, staff sign in only through it; vendors, tenants and
        // owners are unaffected. Every failure gets Fortify's one generic message, and the
        // password is always checked, so neither the answer nor its timing reveals staff.
        Fortify::authenticateUsing(function (Request $request) {
            $email = Str::lower(trim((string) $request->input(Fortify::username())));
            $password = (string) $request->input('password');
            $guesses = app(PasswordGuessLimit::class);

            // Someone is guessing this email's password from many networks; the password is not looked at.
            if ($guesses->refuses($request, $email)) {
                throw ValidationException::withMessages([Fortify::username() => PasswordGuessLimit::MESSAGE]);
            }

            // Refused whether or not it is right, and before any account is looked up,
            // so the answer never says if one exists. The login page opens a
            // popup for this error, which emails a link to choose a new one.
            if (Str::lower(trim($password)) === $email) {
                $guesses->recordFailure($email);

                throw ValidationException::withMessages([
                    'change_password' => 'Your email address can no longer be your password. For your security, you need to update it before you can sign in.',
                ]);
            }

            // The database also matches accented spellings, which would each get their own limit.
            $user = User::where('email', $email)->first();
            $valid = $user !== null
                && Str::lower(trim((string) $user->email)) === $email
                && Hash::check($password, $user->password);

            if (! $valid || StaffAccounts::mustUsePortal($user)) {
                $guesses->recordFailure($email);

                return null;
            }

            return $user;
        });

        Event::listen(function (Login $event): void {
            app(PasswordGuessLimit::class)->rememberSignIn((string) $event->user->email, request()->ip());
        });

        // Someone else's guessing must not keep the owner out of their new password.
        Event::listen(function (PasswordReset $event): void {
            app(PasswordGuessLimit::class)->trust((string) $event->user->email, request()->ip());
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });
    }
}

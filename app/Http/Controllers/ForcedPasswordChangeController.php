<?php

namespace App\Http\Controllers;

use App\Actions\Fortify\PasswordValidationRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Events\PasswordUpdatedViaController;

/**
 * The page someone lands on when their password is still their email
 * (EnsurePasswordIsNotEmail). It asks for no current password, so it only ever works
 * for an account in that state.
 */
class ForcedPasswordChangeController extends Controller
{
    use PasswordValidationRules;

    public function show(Request $request): Response|RedirectResponse
    {
        if (! $request->user()->passwordIsTheirEmail()) {
            return redirect()->intended(config('fortify.home'));
        }

        return Inertia::render('Auth/ChangePassword', [
            'email' => $request->user()->email,
        ]);
    }

    public function update(Request $request, LoginResponse $landing): mixed
    {
        $user = $request->user();

        if (! $user->passwordIsTheirEmail()) {
            return redirect()->intended(config('fortify.home'));
        }

        $validated = $request->validate([
            'password' => $this->passwordRules($user->email),
        ]);

        $user->forceFill(['password' => Hash::make($validated['password'])])->save();

        // Keeps this session signed in: Jetstream ends sessions whose password hash is stale.
        event(new PasswordUpdatedViaController($user));

        return $landing->toResponse($request);
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Puts the bot check on Fortify's sign-in and forgot-password forms, whose
 * routes the package registers itself.
 */
class ProtectSignInForms
{
    public function __construct(private VerifyBotCheck $botCheck) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('POST') && $request->is('login', 'forgot-password')) {
            return $this->botCheck->handle($request, $next);
        }

        return $next($request);
    }
}

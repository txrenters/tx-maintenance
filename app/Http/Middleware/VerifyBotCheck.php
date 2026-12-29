<?php

namespace App\Http\Middleware;

use App\Services\Security\BotCheck;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Asks for the bot check on a form anyone can send without an account.
 */
class VerifyBotCheck
{
    public function __construct(private BotCheck $check) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->check->passes($request->input(BotCheck::FIELD), $request->ip())) {
            throw ValidationException::withMessages([
                'bot_check' => __('We could not confirm you are a person. Please try again, or reload the page.'),
            ]);
        }

        return $next($request);
    }
}

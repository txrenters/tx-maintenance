<?php

namespace App\Services\Security;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cloudflare Turnstile: tells people from scripts on the sign-in forms.
 * Off until both keys are set.
 *
 * When the check itself is broken, by an outage or a wrong key of ours,
 * people are let through and it is logged. The limits per email still hold,
 * and nobody should be shut out because Cloudflare is down.
 */
class BotCheck
{
    /** The field Turnstile adds to the form around it. */
    public const FIELD = 'cf-turnstile-response';

    private const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    /** Answers that say nothing about the visitor. */
    private const OUR_FAULT = ['missing-input-secret', 'invalid-input-secret', 'internal-error'];

    /**
     * The public key for the pages, or null while the check is off.
     */
    public function siteKey(): ?string
    {
        $siteKey = config('services.turnstile.site_key');

        return filled($siteKey) && filled(config('services.turnstile.secret_key')) ? (string) $siteKey : null;
    }

    /**
     * Whether a form may go ahead. Each token works once, so ask once per request.
     */
    public function passes(mixed $token, ?string $ip): bool
    {
        if ($this->siteKey() === null) {
            return true;
        }

        if (! is_string($token) || $token === '' || strlen($token) > 2048) {
            return false;
        }

        try {
            $response = Http::asForm()->connectTimeout(3)->timeout(5)->post(self::VERIFY_URL, [
                'secret' => config('services.turnstile.secret_key'),
                'response' => $token,
                'remoteip' => $ip,
            ]);
        } catch (ConnectionException $exception) {
            Log::error('Bot check skipped: Cloudflare could not be reached.', ['error' => $exception->getMessage()]);

            return true;
        }

        if ($response->json('success') === true) {
            return true;
        }

        $codes = (array) $response->json('error-codes', []);

        if ($response->serverError() || array_intersect($codes, self::OUR_FAULT) !== []) {
            Log::error('Bot check skipped: Cloudflare could not answer.', ['status' => $response->status(), 'codes' => $codes]);

            return true;
        }

        return false;
    }
}

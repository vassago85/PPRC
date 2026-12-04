<?php

namespace App\Services\Security;

use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * Server-side verification of a Cloudflare Turnstile challenge token.
 *
 * Behaviour:
 *   - If no secret is configured (local dev, test, or Site Settings not populated),
 *     verification is a no-op so forms keep working without the challenge.
 *   - When a secret IS configured, a missing or invalid token raises a
 *     ValidationException keyed to the given field so callers can surface it
 *     next to the widget (or in a flash bag) with no extra plumbing.
 */
class TurnstileVerifier
{
    /**
     * Verify the given Turnstile token. Fails open when no secret is set.
     *
     * @param  string|null  $token      Value from the `cf-turnstile-response` form field.
     * @param  string|null  $remoteIp   Client IP (optional but recommended; CF uses it for scoring).
     * @param  string       $fieldName  Validation key used in the thrown ValidationException.
     *
     * @throws ValidationException when a secret is configured and the token is missing / rejected.
     */
    public function verify(?string $token, ?string $remoteIp = null, string $fieldName = 'cf-turnstile-response'): void
    {
        $secret = config('services.turnstile.secret_key');

        if (blank($secret)) {
            return;
        }

        if (blank($token)) {
            throw ValidationException::withMessages([
                $fieldName => ['Please complete the security check.'],
            ]);
        }

        $response = Http::asForm()->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
            'secret'   => $secret,
            'response' => $token,
            'remoteip' => $remoteIp,
        ]);

        if (! $response->json('success')) {
            throw ValidationException::withMessages([
                $fieldName => ['Security verification failed. Please try again.'],
            ]);
        }
    }
}

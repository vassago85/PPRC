<?php

namespace App\Support\Payments;

/**
 * Single source of truth for "is the Shooting Sports card gateway configured?".
 *
 * Buttons on the member side and status strips in the admin both check this
 * so a half-configured deploy (keys pasted but webhook secret missing, say)
 * doesn't leak a "Pay by card" button that will blow up on click.
 */
final class CardPayments
{
    public static function enabled(): bool
    {
        $cfg = config('services.shootingsports', []);

        return filled($cfg['base_url'] ?? null)
            && filled($cfg['key_id'] ?? null)
            && filled($cfg['signing_secret'] ?? null)
            && filled($cfg['webhook_secret'] ?? null);
    }
}

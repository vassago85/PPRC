<?php

namespace App\Support\Payments;

/**
 * Single source of truth for "does the portal still advertise EFT?".
 *
 * Member-facing EFT instructions + proof-of-payment upload are hidden
 * entirely when this returns false — we'd rather have no EFT at all than
 * EFT uploads sitting unchecked in someone's inbox for weeks.
 *
 * Admin / treasurer paths in Filament don't consult this flag; staff can
 * still record a one-off EFT for a cash walk-in or cheque regardless.
 */
final class EftPayments
{
    public static function enabled(): bool
    {
        return (bool) config('payments.eft_enabled', false);
    }
}

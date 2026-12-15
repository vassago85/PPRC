<?php

namespace App\Enums;

/**
 * Lifecycle of a Shooting Sports card-checkout row on the PPRC side.
 *
 * Mirrors the remote statuses on Shooting Sports plus one PPRC-only state
 * (`mismatch`), which fires when the amount Paystack confirmed differs from
 * the amount we expected to settle. Settlement halts and an admin picks it
 * up — we don't try to "guess" what the member meant to pay.
 */
enum CardCheckoutStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Failed = 'failed';
    case Expired = 'expired';
    case Mismatch = 'mismatch';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Awaiting payment',
            self::Paid => 'Paid',
            self::Failed => 'Card declined',
            self::Expired => 'Expired',
            self::Mismatch => 'Amount mismatch',
        };
    }
}

<?php

namespace App\Services\Payments\ShootingSports;

use RuntimeException;

/**
 * Thrown by ShootingSportsGateway when card payments can't be offered right
 * now — either the partner is misconfigured, the payee isn't accepting
 * online payments, or Shooting Sports is unreachable. The UI catches this
 * and falls back to EFT with a clear message so the member isn't stuck.
 *
 * Deliberately not a ValidationException — this isn't the member's fault.
 */
class CardPaymentsUnavailable extends RuntimeException
{
    public static function payeeNotReady(): self
    {
        return new self('The payee is not configured to accept online payments yet.');
    }

    public static function alreadyPaid(string $reference): self
    {
        return new self("Checkout for {$reference} is already paid on Shooting Sports.");
    }

    public static function referenceConflict(string $reference): self
    {
        return new self("A different checkout already exists for {$reference}.");
    }

    public static function transport(string $reason): self
    {
        return new self("Couldn't reach Shooting Sports: {$reason}");
    }

    public static function notConfigured(): self
    {
        return new self('Card payments are not configured yet — set Payments (Shooting Sports) in Site Settings.');
    }
}

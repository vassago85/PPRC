<?php

namespace App\Services\Payments\ShootingSports;

use Carbon\CarbonImmutable;

/**
 * What `GET /api/partner/v1/checkouts/{reference}` returns. Represents the
 * remote view of a checkout; the gateway converts the HTTP payload into
 * this DTO so the settler and return page don't have to parse raw JSON.
 *
 * `paystackReference`, `paidAt`, and `channel` are only populated once
 * Shooting Sports has confirmed the card charge. `expiresAt` is populated
 * while the checkout is still accepting payments, so the reconcile command
 * can decide whether to keep polling or flip the row to Expired locally.
 */
final readonly class CardCheckoutStatus
{
    public function __construct(
        public string $reference,
        public ?string $paystackReference,
        public string $status,
        public int $amountCents,
        public string $currency,
        public ?CarbonImmutable $paidAt,
        public ?CarbonImmutable $expiresAt,
        public ?string $channel,
    ) {}

    public function isPaid(): bool
    {
        return $this->status === 'paid';
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isFailed(): bool
    {
        return $this->status === 'failed';
    }

    public function isExpired(): bool
    {
        return $this->status === 'expired';
    }

    public static function fromArray(array $payload): self
    {
        return new self(
            reference: (string) ($payload['reference'] ?? ''),
            paystackReference: $payload['paystack_reference'] ?? null,
            status: (string) ($payload['status'] ?? 'pending'),
            amountCents: (int) ($payload['amount_cents'] ?? 0),
            currency: (string) ($payload['currency'] ?? 'ZAR'),
            paidAt: isset($payload['paid_at']) && $payload['paid_at']
                ? CarbonImmutable::parse($payload['paid_at'])
                : null,
            expiresAt: isset($payload['expires_at']) && $payload['expires_at']
                ? CarbonImmutable::parse($payload['expires_at'])
                : null,
            channel: $payload['channel'] ?? null,
        );
    }
}

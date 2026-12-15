<?php

namespace App\Services\Payments\ShootingSports;

use Carbon\CarbonImmutable;

/**
 * What `GET /api/partner/v1/checkouts/{public_token}?reference=…` returns.
 * Represents the remote view of a checkout; the gateway converts the HTTP
 * payload into this DTO so the settler and return page don't have to parse
 * raw JSON.
 *
 * `paystackReference`, `paidAt`, and `channel` are only populated once
 * Shooting Sports has confirmed the card charge. `publicToken` echoes back
 * the path segment used in the lookup; `reference` is PPRC's own reference
 * (`partner_reference` on the wire) for cross-check.
 */
final readonly class CardCheckoutStatus
{
    public function __construct(
        public string $publicToken,
        public string $reference,
        public ?string $paystackReference,
        public string $status,
        public int $amountCents,
        public string $currency,
        public ?CarbonImmutable $paidAt,
        public ?string $channel,
    ) {
    }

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
        $paidAt = isset($payload['paid_at']) && $payload['paid_at']
            ? CarbonImmutable::parse($payload['paid_at'])
            : null;

        return new self(
            publicToken: (string) ($payload['public_token'] ?? ''),
            reference: (string) ($payload['partner_reference'] ?? ''),
            paystackReference: $payload['paystack_reference'] ?? null,
            status: (string) ($payload['status'] ?? 'pending'),
            amountCents: (int) ($payload['amount'] ?? 0),
            currency: (string) ($payload['currency'] ?? 'ZAR'),
            paidAt: $paidAt,
            channel: $payload['channel'] ?? null,
        );
    }
}

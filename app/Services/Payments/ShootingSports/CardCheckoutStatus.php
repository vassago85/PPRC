<?php

namespace App\Services\Payments\ShootingSports;

use Carbon\CarbonImmutable;

/**
 * What `GET /api/partner/v1/checkouts/{reference}` returns. Represents the
 * remote view of a checkout; the gateway converts the HTTP payload into
 * this DTO so the settler and return page don't have to parse raw JSON.
 *
 * `paystackReference` and `paidAt` are only populated once Shooting Sports
 * has confirmed the card charge. `channel` records what Paystack said about
 * how the money arrived (card / eft / qr), echoed from the verified
 * transaction — useful for the admin's "where did this come from" story.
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

    public static function fromArray(array $payload): self
    {
        $paidAt = isset($payload['paid_at']) && $payload['paid_at']
            ? CarbonImmutable::parse($payload['paid_at'])
            : null;

        return new self(
            reference: (string) ($payload['reference'] ?? ''),
            paystackReference: $payload['paystack_reference'] ?? null,
            status: (string) ($payload['status'] ?? 'pending'),
            amountCents: (int) ($payload['amount_cents'] ?? 0),
            currency: (string) ($payload['currency'] ?? 'ZAR'),
            paidAt: $paidAt,
            channel: $payload['channel'] ?? null,
        );
    }
}

<?php

namespace App\Services\Payments\ShootingSports;

use Carbon\CarbonImmutable;

/**
 * What `POST /api/partner/v1/checkouts` returns. The gateway hands this back
 * so callers don't have to rummage through the HTTP response themselves.
 *
 * `publicToken` is SS's own opaque identifier for the checkout; **PPRC must
 * use this as the path segment on every subsequent status call** — the
 * partner_reference is only accepted as a query string for cross-check.
 * `expiresAt` is persisted on the local `card_checkouts` row so the reconcile
 * command and the webhook controller know when a checkout can no longer be
 * resuscitated.
 */
final readonly class CardCheckoutResponse
{
    public function __construct(
        public string $publicToken,
        public string $status,
        public string $payUrl,
        public ?CarbonImmutable $expiresAt,
    ) {
    }

    public static function fromArray(array $payload): self
    {
        $expiresAt = isset($payload['expires_at']) && $payload['expires_at']
            ? CarbonImmutable::parse($payload['expires_at'])
            : null;

        return new self(
            publicToken: (string) ($payload['public_token'] ?? ''),
            status: (string) ($payload['status'] ?? 'pending'),
            payUrl: (string) ($payload['pay_url'] ?? ''),
            expiresAt: $expiresAt,
        );
    }
}

<?php

namespace App\Services\Payments\ShootingSports;

use Carbon\CarbonImmutable;

/**
 * What `POST /api/partner/v1/checkouts` returns. The gateway hands this back
 * so callers don't have to rummage through the HTTP response themselves.
 *
 * `publicToken` is SS's own opaque receipt identifier; PPRC stores it on the
 * local row **as metadata** for ops cross-referencing. It is not used as a
 * lookup key anywhere — status GETs, webhook resolution and reconcile all
 * key off `reference`. SS may or may not include it in a given 201 response
 * (regressions on their side have been seen), so this field is nullable;
 * callers must not depend on it being set.
 *
 * `expiresAt` is persisted on the local `card_checkouts` row so the reconcile
 * command and the webhook controller know when a checkout can no longer be
 * resuscitated.
 */
final readonly class CardCheckoutResponse
{
    public function __construct(
        public ?string $publicToken,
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

        // Absent or empty → null. Never '', so we don't collide on the DB
        // column: empty strings were treated as a real value by Postgres,
        // which collapsed every "SS skipped public_token" row onto the same
        // empty-string key and 500ed the second member through the flow.
        $publicToken = isset($payload['public_token']) && $payload['public_token'] !== ''
            ? (string) $payload['public_token']
            : null;

        return new self(
            publicToken: $publicToken,
            status: (string) ($payload['status'] ?? 'pending'),
            payUrl: (string) ($payload['pay_url'] ?? ''),
            expiresAt: $expiresAt,
        );
    }
}

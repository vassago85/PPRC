<?php

namespace App\Services\Payments\ShootingSports;

/**
 * What `POST /api/partner/v1/checkouts` returns. The gateway hands this back
 * so callers don't have to rummage through the HTTP response themselves.
 * `payUrl` is the only thing the UI actually needs — redirect the member
 * there — but we keep `status` + `reference` for logging and parity with
 * the GET endpoint's response shape.
 */
final readonly class CardCheckoutResponse
{
    public function __construct(
        public string $reference,
        public string $status,
        public string $payUrl,
    ) {
    }

    public static function fromArray(array $payload): self
    {
        return new self(
            reference: (string) ($payload['reference'] ?? ''),
            status: (string) ($payload['status'] ?? 'pending'),
            payUrl: (string) ($payload['pay_url'] ?? ''),
        );
    }
}

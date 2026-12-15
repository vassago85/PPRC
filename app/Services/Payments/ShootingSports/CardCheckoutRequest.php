<?php

namespace App\Services\Payments\ShootingSports;

/**
 * Shape of a `POST /api/partner/v1/checkouts` call to the Shooting Sports
 * partner API. All fields are required by the spec; the one exception is
 * `payee` which is left null for payments that should settle into PPRC's
 * own subaccount (the default). A non-null payee is a sub-organisation slug
 * on Shooting Sports — currently unused on PPRC, reserved for per-match-
 * director payouts once the federation sub-org work lands.
 */
final readonly class CardCheckoutRequest
{
    public function __construct(
        public string $reference,
        public string $purpose,
        public int $amountCents,
        public string $email,
        public string $description,
        public string $returnUrl,
        public string $currency = 'ZAR',
        public ?string $payee = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'reference' => $this->reference,
            'purpose' => $this->purpose,
            'amount_cents' => $this->amountCents,
            'currency' => $this->currency,
            'email' => $this->email,
            'description' => $this->description,
            'return_url' => $this->returnUrl,
            'payee' => $this->payee,
        ];
    }
}

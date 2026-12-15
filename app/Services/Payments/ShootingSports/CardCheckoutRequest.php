<?php

namespace App\Services\Payments\ShootingSports;

/**
 * Shape of a `POST /api/partner/v1/checkouts` call to the Shooting Sports
 * partner API. Field names on the wire are **Shooting Sports' names**, not
 * the internal PHP names — SS uses `partner_reference`, `amount`,
 * `customer_email`, `customer_name` and `payee_organisation_slug`. We keep
 * PHP property names closer to PPRC's own vocabulary and serialize them to
 * the SS names in `toArray()`.
 *
 * The slug tells SS which sub-organisation on their side (and therefore
 * which Paystack subaccount) the money should settle into. For PPRC that's
 * always 'pprc' unless a per-match-director payout ever gets wired up.
 */
final readonly class CardCheckoutRequest
{
    public function __construct(
        public string $reference,
        public string $purpose,
        public int $amountCents,
        public string $email,
        public string $customerName,
        public string $description,
        public string $returnUrl,
        public string $currency = 'ZAR',
        public string $organisationSlug = 'pprc',
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'partner_reference' => $this->reference,
            'purpose' => $this->purpose,
            'amount' => $this->amountCents,
            'currency' => $this->currency,
            'customer_email' => $this->email,
            'customer_name' => $this->customerName,
            'description' => $this->description,
            'return_url' => $this->returnUrl,
            'payee_organisation_slug' => $this->organisationSlug,
        ];
    }
}

<?php

namespace App\Livewire\Concerns;

use App\Models\CardCheckout;
use App\Services\Payments\ShootingSports\CardCheckoutRequest;
use App\Services\Payments\ShootingSports\CardPaymentsUnavailable;
use App\Services\Payments\ShootingSports\ShootingSportsGateway;
use Illuminate\Support\Facades\Log;
use Livewire\Features\SupportRedirects\Redirector;

/**
 * Shared "Pay by card" glue for the Livewire components that have to start
 * a Shooting Sports checkout — portal dashboard (membership), portal
 * membership page, portal registrations (match entries) and shop checkout.
 *
 * Centralises the reuse-if-pending behaviour, the row creation and the
 * UnavailableException handling so every entry point behaves identically
 * and the flash copy is consistent.
 */
trait StartsCardCheckout
{
    /**
     * Reuse the existing pending card_checkouts row for this payable if the
     * amount still matches; otherwise create a fresh checkout on Shooting
     * Sports and persist a new row. Redirects to the Shooting Sports pay
     * page on success. On CardPaymentsUnavailable, flashes an error and
     * returns null so the UI falls back to the EFT instructions.
     */
    protected function startCardCheckout(
        ShootingSportsGateway $gateway,
        string $purpose,
        string $payableType,
        int $payableId,
        string $reference,
        int $amountCents,
        string $email,
        string $customerName,
        string $description,
    ): ?Redirector {
        $existing = CardCheckout::query()
            ->where('payable_type', $payableType)
            ->where('payable_id', $payableId)
            ->where('reference', $reference)
            ->where('status', \App\Enums\CardCheckoutStatus::Pending->value)
            ->first();

        if ($existing && $existing->amount_cents === $amountCents && filled($existing->pay_url)) {
            // Same amount still owed and the pay page is still live. Shooting
            // Sports expires the checkout on its own (hourly job + webhook);
            // reconcile sweeps mark the row expired here before that happens,
            // so we won't reuse a stale pay_url pointing at nothing.
            return redirect()->away($existing->pay_url);
        }

        try {
            $response = $gateway->createCheckout(new CardCheckoutRequest(
                reference: $reference,
                purpose: $purpose,
                amountCents: $amountCents,
                email: $email,
                customerName: $customerName,
                description: $description,
                returnUrl: route('payments.card.return', ['reference' => $reference]),
            ));
        } catch (CardPaymentsUnavailable $e) {
            Log::info('startCardCheckout: fell back to EFT', [
                'reference' => $reference,
                'reason' => $e->getMessage(),
            ]);

            session()->flash('flash_error', 'Card payments are unavailable right now — please use EFT or try again in a few minutes.');

            return null;
        }

        CardCheckout::query()->updateOrCreate(
            ['reference' => $reference],
            [
                'payable_type' => $payableType,
                'payable_id' => $payableId,
                'purpose' => $purpose,
                'amount_cents' => $amountCents,
                'public_token' => $response->publicToken,
                'pay_url' => $response->payUrl,
                'expires_at' => $response->expiresAt,
                'status' => \App\Enums\CardCheckoutStatus::Pending->value,
                'created_by_user_id' => auth()->id(),
            ],
        );

        return redirect()->away($response->payUrl);
    }
}

<?php

namespace App\Services\Payments;

use App\Enums\CardCheckoutStatus;
use App\Enums\EventRegistrationStatus;
use App\Enums\MatchPaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\ShopOrderStatus;
use App\Models\CardCheckout;
use App\Models\EventRegistration;
use App\Models\MembershipPayment;
use App\Models\ShopOrder;
use App\Services\Events\MatchEntryPaymentRequestService;
use App\Services\Membership\MemberService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Applies a confirmed card payment from Shooting Sports to the thing the
 * member was paying for. Three purposes supported, same shape for all:
 *
 *  - membership   -> activate the membership, mark the payment Confirmed
 *                    with provider=paystack and the paystack_reference set.
 *                    Falls back to "already active + record deposit" so a
 *                    double-pay or late-arriving card doesn't silently drop
 *                    the money on the floor.
 *  - match_entry  -> stamp paid_at, payment_method=Card, and bump
 *                    Registered/Waitlisted to Confirmed, then email the
 *                    shooter the same confirmation an admin would trigger.
 *  - shop_order   -> flip to Paid with paystack_reference set.
 *
 * All three run inside a transaction with the card_checkouts row locked for
 * update, so a webhook notification and the return page can't both settle
 * the same checkout. Idempotency is driven by `settled_at` — a second call
 * sees it and returns AlreadySettled without touching the payable.
 *
 * Amount mismatches are not settled: the checkout is marked `mismatch`
 * (requires an admin) and the caller gets SettleResult::Mismatch back so
 * it can log / alert. We never try to guess what the member meant to pay.
 */
class CardPaymentSettler
{
    public function __construct(
        protected MemberService $memberService,
        protected MatchEntryPaymentRequestService $confirmations,
    ) {
    }

    public function settle(
        CardCheckout $checkout,
        int $amountCents,
        string $paystackReference,
        CarbonInterface $paidAt,
    ): SettleResult {
        return DB::transaction(function () use ($checkout, $amountCents, $paystackReference, $paidAt) {
            $locked = CardCheckout::query()->whereKey($checkout->id)->lockForUpdate()->first();

            if ($locked === null) {
                throw new RuntimeException("Card checkout {$checkout->id} vanished between read and lock.");
            }

            // Idempotency guard: a webhook racing a return page or a reconcile
            // sweep catching up to the same payment all meet here and no-op
            // if the first one already applied it.
            if ($locked->isSettled()) {
                return SettleResult::AlreadySettled;
            }

            if ($amountCents !== $locked->amount_cents) {
                $locked->update([
                    'status' => CardCheckoutStatus::Mismatch,
                    'paid_at' => $paidAt,
                    'paystack_reference' => $paystackReference,
                ]);

                Log::warning('Card payment amount mismatch, not settled', [
                    'checkout_id' => $locked->id,
                    'reference' => $locked->reference,
                    'expected_cents' => $locked->amount_cents,
                    'received_cents' => $amountCents,
                    'paystack_reference' => $paystackReference,
                ]);

                return SettleResult::Mismatch;
            }

            match ($locked->purpose) {
                CardCheckout::PURPOSE_MEMBERSHIP => $this->settleMembership($locked, $paidAt, $paystackReference),
                CardCheckout::PURPOSE_MATCH_ENTRY => $this->settleMatchEntry($locked, $paidAt, $paystackReference),
                CardCheckout::PURPOSE_SHOP_ORDER => $this->settleShopOrder($locked, $paidAt, $paystackReference),
                CardCheckout::PURPOSE_TEST => $this->settleTest($locked),
                default => throw new RuntimeException("Unknown card-checkout purpose: {$locked->purpose}"),
            };

            $locked->update([
                'status' => CardCheckoutStatus::Paid,
                'paid_at' => $paidAt,
                'settled_at' => now(),
                'paystack_reference' => $paystackReference,
            ]);

            return SettleResult::Settled;
        });
    }

    /**
     * Membership: approvedBy is null (system-settled). MemberService::activate()
     * updates the payment to Confirmed, then we overlay provider + reference
     * and re-stamp confirmed_at to the actual Paystack paid-at (not now()).
     * The "already active" branch catches a card arriving late, after an admin
     * approved the member by hand — we record the deposit instead of silently
     * ignoring it.
     */
    protected function settleMembership(CardCheckout $checkout, CarbonInterface $paidAt, string $paystackRef): void
    {
        $payment = MembershipPayment::query()
            ->where('id', $checkout->payable_id)
            ->with('membership')
            ->firstOrFail();

        if (! $payment->membership) {
            throw new RuntimeException("MembershipPayment {$payment->id} has no membership attached.");
        }

        $this->memberService->activate($payment->membership, approvedBy: null);

        // Overlay the card-flavoured fields. MemberService::activate() always
        // sets confirmed_at = now() and provider stays as-is (ManualEft from
        // the EFT flow). Swap in the real card data so the admin's "where did
        // this money come from" story matches reality.
        $payment->refresh()->update([
            'status' => PaymentStatus::Confirmed,
            'provider' => PaymentProvider::Paystack,
            'paystack_reference' => $paystackRef,
            'confirmed_at' => $paidAt,
            'confirmed_by_user_id' => null,
        ]);
    }

    /**
     * Match entry: Card-method, confirmed, and fire the same confirmation
     * email the admin's "Mark paid" button would.
     */
    protected function settleMatchEntry(CardCheckout $checkout, CarbonInterface $paidAt, string $paystackRef): void
    {
        $entry = EventRegistration::query()
            ->where('id', $checkout->payable_id)
            ->with(['event', 'member.user'])
            ->firstOrFail();

        $updates = [
            'paid_at' => $paidAt,
            'payment_method' => MatchPaymentMethod::Card->value,
            'marked_paid_by_user_id' => null,
        ];

        if (in_array($entry->status, [EventRegistrationStatus::Registered, EventRegistrationStatus::Waitlisted], true)) {
            $updates['status'] = EventRegistrationStatus::Confirmed;
        }

        $entry->update($updates);

        $this->confirmations->sendConfirmation($entry);
    }

    /**
     * Shop order: provider = paystack, Paystack reference captured, status
     * flipped to Paid. Nothing fulfilment-related changes — that's still
     * on the admin until the item ships.
     */
    protected function settleShopOrder(CardCheckout $checkout, CarbonInterface $paidAt, string $paystackRef): void
    {
        $order = ShopOrder::query()
            ->where('id', $checkout->payable_id)
            ->firstOrFail();

        $order->update([
            'status' => ShopOrderStatus::Paid->value,
            'payment_provider' => PaymentProvider::Paystack->value,
            'paystack_reference' => $paystackRef,
            'confirmed_at' => $paidAt,
        ]);
    }

    /**
     * Admin smoke-test checkouts (Site Settings → "Test card payment (R10)")
     * aren't tied to any payable, so there's nothing to settle. The outer
     * settle() method still stamps status / paid_at / settled_at / paystack
     * reference once this returns, which is exactly what we want — the
     * admin sees a Paid row in `card_checkouts` and knows the webhook
     * signature + delivery actually worked end-to-end.
     */
    protected function settleTest(CardCheckout $checkout): void
    {
        Log::info('Card payment test checkout settled', [
            'checkout_id' => $checkout->id,
            'reference' => $checkout->reference,
        ]);
    }
}

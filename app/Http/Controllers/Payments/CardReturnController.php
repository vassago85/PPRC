<?php

namespace App\Http\Controllers\Payments;

use App\Enums\CardCheckoutStatus;
use App\Http\Controllers\Controller;
use App\Models\CardCheckout;
use App\Models\EventRegistration;
use App\Models\MembershipPayment;
use App\Models\ShopOrder;
use App\Services\Payments\CardPaymentSettler;
use App\Services\Payments\ShootingSports\CardPaymentsUnavailable;
use App\Services\Payments\ShootingSports\ShootingSportsGateway;
use App\Services\Payments\SettleResult;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Where a member lands after pressing "Back to PPRC" on the Shooting Sports
 * pay-page receipt. The route is behind auth — see routes/web.php — so an
 * unauthenticated bounce-back gets sent through login first and redirected
 * back here.
 *
 * Instant-confirm path: we call fetchCheckout() straight away. If SS already
 * marked it paid (very likely by the time the member clicks back; the
 * webhook usually beats the browser), we settle it right here so the "your
 * payment was received" page is the first thing they see. If the webhook
 * beat us, settler returns AlreadySettled and we still show "paid".
 *
 * Ownership check: the checkout's created_by_user_id must match the signed-in
 * user OR the signed-in user must own the underlying payable (for a shared
 * device signed in as a different household member after payment). Everything
 * else 404s — we don't confirm or deny the existence of someone else's
 * checkout by URL guessing.
 */
class CardReturnController extends Controller
{
    public function __construct(
        protected ShootingSportsGateway $gateway,
        protected CardPaymentSettler $settler,
    ) {
    }

    public function __invoke(Request $request): View
    {
        $reference = (string) $request->query('reference', '');

        if ($reference === '') {
            abort(404);
        }

        $checkout = CardCheckout::query()->where('reference', $reference)->first();

        if ($checkout === null) {
            abort(404);
        }

        abort_unless($this->userMayView($checkout, $request->user()), 404);

        // If we still think it's pending, ask SS for the authoritative state.
        // Transport errors here don't block the page — fall through to the
        // "still confirming" copy and let the reconcile command catch up.
        if ($checkout->isPending() && filled($checkout->public_token)) {
            try {
                $remote = $this->gateway->fetchCheckout($checkout->public_token, $reference);

                if ($remote !== null && $remote->isPaid() && $remote->paidAt && $remote->paystackReference) {
                    $this->settler->settle(
                        checkout: $checkout,
                        amountCents: $remote->amountCents,
                        paystackReference: $remote->paystackReference,
                        paidAt: $remote->paidAt,
                    );
                    $checkout->refresh();
                }
            } catch (CardPaymentsUnavailable|Throwable $e) {
                Log::info('Card return: fetch-and-settle best-effort failed', [
                    'reference' => $reference,
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        return view('payments.card-return', [
            'checkout' => $checkout,
            'status' => $checkout->status,
            'paidAt' => $checkout->paid_at,
            'amountCents' => $checkout->amount_cents,
            'payable' => $checkout->payable,
            'nextAction' => $this->nextActionFor($checkout),
        ]);
    }

    /**
     * Allow the user who started the checkout, or the user who owns the
     * underlying payable (for households sharing a device).
     */
    protected function userMayView(CardCheckout $checkout, $user): bool
    {
        if ($user === null) {
            return false;
        }

        if ($checkout->created_by_user_id === $user->id) {
            return true;
        }

        $payable = $checkout->payable;
        $memberId = $user->member?->id;

        return match (true) {
            $payable instanceof MembershipPayment => $payable->membership?->member_id === $memberId,
            $payable instanceof EventRegistration => $memberId !== null
                && in_array($payable->member_id, $user->member?->householdMembers()->pluck('id')->all() ?? [], true),
            $payable instanceof ShopOrder => $payable->user_id === $user->id,
            default => false,
        };
    }

    /**
     * Where the member should go next, depending on what they paid for. Used
     * for the "back to dashboard / order / match" CTA under the receipt.
     *
     * @return array{href: string, label: string}
     */
    protected function nextActionFor(CardCheckout $checkout): array
    {
        return match ($checkout->purpose) {
            CardCheckout::PURPOSE_MEMBERSHIP => ['href' => route('portal.dashboard'), 'label' => 'Back to dashboard'],
            CardCheckout::PURPOSE_MATCH_ENTRY => ['href' => route('portal.registrations'), 'label' => 'Back to my registrations'],
            CardCheckout::PURPOSE_SHOP_ORDER => ['href' => url('/shop'), 'label' => 'Back to the shop'],
            CardCheckout::PURPOSE_TEST => ['href' => url('/admin/settings'), 'label' => 'Back to site settings'],
            default => ['href' => route('portal.dashboard'), 'label' => 'Back to dashboard'],
        };
    }
}

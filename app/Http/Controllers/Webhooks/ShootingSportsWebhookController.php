<?php

namespace App\Http\Controllers\Webhooks;

use App\Enums\CardCheckoutStatus as CheckoutStatus;
use App\Http\Controllers\Controller;
use App\Models\CardCheckout;
use App\Services\Payments\CardPaymentSettler;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Receives signed notifications from Shooting Sports when a partner checkout
 * is confirmed as paid / failed / expired.
 *
 * Signature scheme (shared with outbound — see ShootingSportsGateway):
 *
 *   X-Partner-Timestamp: unix seconds (must be within 5 minutes of now)
 *   X-Partner-Signature: hex(hmac_sha256(timestamp + "." + rawBody, webhook_secret))
 *   X-Partner-Key:       informational — the partner identifier SS expects
 *                        us to recognise. We accept the request as long as
 *                        the signature verifies.
 *
 * Supported `event` values (spec §Flow-to-build, step 4):
 *  - partner_checkout.paid    → settle the payable
 *  - partner_checkout.failed  → mark the checkout as failed, member retries
 *  - partner_checkout.expired → mark the checkout as expired
 *
 * Response contract:
 *  - 204 No Content  → processed (or safely deduped); SS stops retrying.
 *  - 4xx             → permanent failure (bad signature, bad body, unknown
 *                      reference). SS stops retrying.
 *  - 5xx             → transient failure (settler threw); SS retries with
 *                      backoff per its own schedule.
 *
 * Deliveries are treated as idempotent — a `paid` event may arrive twice and
 * must not double-settle. Idempotency is enforced by CardPaymentSettler via
 * `lockForUpdate` + `settled_at` guard.
 */
class ShootingSportsWebhookController extends Controller
{
    public function __construct(
        protected CardPaymentSettler $settler,
    ) {}

    public function __invoke(Request $request): Response
    {
        $secret = (string) config('services.shootingsports.webhook_secret', '');

        if ($secret === '') {
            Log::warning('ShootingSports webhook received but no secret configured; rejecting.');

            return response('', 503);
        }

        $timestamp = (string) $request->header('X-Partner-Timestamp', '');
        $signature = (string) $request->header('X-Partner-Signature', '');
        $rawBody = (string) $request->getContent();

        if (! $this->verifySignature($timestamp, $signature, $rawBody, $secret)) {
            Log::warning('ShootingSports webhook signature mismatch', [
                'ip' => $request->ip(),
                'has_signature' => $signature !== '',
                'has_timestamp' => $timestamp !== '',
            ]);

            return response('', 401);
        }

        $payload = json_decode($rawBody, true);

        if (! is_array($payload)) {
            Log::warning('ShootingSports webhook body was not JSON', [
                'body_size' => strlen($rawBody),
            ]);

            return response('', 400);
        }

        $event = (string) ($payload['event'] ?? '');
        $reference = (string) ($payload['reference'] ?? '');
        $publicToken = (string) ($payload['public_token'] ?? '');

        if ($reference === '' && $publicToken === '') {
            Log::warning('ShootingSports webhook missing both reference and public_token');

            return response('', 400);
        }

        $checkout = $this->resolveCheckout($reference, $publicToken);

        if ($checkout === null) {
            // .failed / .expired for a checkout PPRC doesn't know about is
            // the common case when a pending row was discarded locally
            // (e.g. fresh DB). Return 204 so SS marks the delivery done and
            // stops retrying — there's nothing to act on. For .paid the
            // same symptom is a real anomaly (lost settlement), so keep
            // the 404 + warning so it surfaces.
            if ($event === 'partner_checkout.paid') {
                Log::warning('ShootingSports webhook paid for unknown checkout', [
                    'event' => $event,
                    'reference' => $reference,
                    'public_token' => $publicToken,
                ]);

                return response('', 404);
            }

            Log::info('ShootingSports webhook for unknown checkout; acknowledging', [
                'event' => $event,
                'reference' => $reference,
                'public_token' => $publicToken,
            ]);

            return response('', 204);
        }

        try {
            return match ($event) {
                'partner_checkout.paid' => $this->handlePaid($checkout, $payload),
                'partner_checkout.failed' => $this->handleFailed($checkout, $payload),
                'partner_checkout.expired' => $this->handleExpired($checkout),
                default => $this->acknowledgeUnknown($event),
            };
        } catch (Throwable $e) {
            Log::error('ShootingSports webhook handler threw', [
                'event' => $event,
                'reference' => $checkout->reference,
                'exception' => $e->getMessage(),
            ]);

            // 500 so SS keeps retrying — the reconcile command is the
            // secondary safety net, not the primary one.
            return response('', 500);
        }
    }

    /**
     * Match by partner_reference first (that's PPRC's unique key), fall back
     * to public_token. Both are indexed; one is usually enough.
     */
    protected function resolveCheckout(string $reference, string $publicToken): ?CardCheckout
    {
        if ($reference !== '') {
            $hit = CardCheckout::query()->where('reference', $reference)->first();
            if ($hit !== null) {
                return $hit;
            }
        }

        if ($publicToken !== '') {
            return CardCheckout::query()->where('public_token', $publicToken)->first();
        }

        return null;
    }

    protected function handlePaid(CardCheckout $checkout, array $payload): Response
    {
        $result = $this->settler->settle(
            checkout: $checkout,
            amountCents: (int) ($payload['amount_cents'] ?? 0),
            paystackReference: (string) ($payload['paystack_reference'] ?? ''),
            paidAt: CarbonImmutable::parse($payload['paid_at'] ?? now()),
        );

        Log::info('ShootingSports webhook settled', [
            'reference' => $checkout->reference,
            'result' => $result->value,
        ]);

        return response('', 204);
    }

    /**
     * Card decline (or any Paystack-side failure). We flag the checkout so
     * the member can retry and the admin has an audit trail, but we don't
     * touch the underlying payable — it stays pending so the member can
     * either try again by card or (if EFT is still enabled) pay the EFT way.
     * Guarded by lockForUpdate so a concurrent `paid` webhook wins cleanly.
     */
    protected function handleFailed(CardCheckout $checkout, array $payload): Response
    {
        DB::transaction(function () use ($checkout) {
            $fresh = CardCheckout::query()->lockForUpdate()->findOrFail($checkout->id);

            if ($fresh->isSettled()) {
                // A `paid` already won the race; don't demote.
                return;
            }

            if ($fresh->status === CheckoutStatus::Paid) {
                return;
            }

            $fresh->update(['status' => CheckoutStatus::Failed]);
        });

        Log::info('ShootingSports webhook failed event processed', [
            'reference' => $checkout->reference,
            'reason' => $payload['reason'] ?? null,
        ]);

        return response('', 204);
    }

    /**
     * SS's hourly expiry job flipped the checkout to expired. Mirror locally
     * so the reconcile command stops polling and the member can start fresh.
     */
    protected function handleExpired(CardCheckout $checkout): Response
    {
        DB::transaction(function () use ($checkout) {
            $fresh = CardCheckout::query()->lockForUpdate()->findOrFail($checkout->id);

            if ($fresh->isSettled()) {
                return;
            }

            if ($fresh->status === CheckoutStatus::Paid) {
                return;
            }

            $fresh->update(['status' => CheckoutStatus::Expired]);
        });

        Log::info('ShootingSports webhook expired event processed', [
            'reference' => $checkout->reference,
        ]);

        return response('', 204);
    }

    protected function acknowledgeUnknown(string $event): Response
    {
        Log::info('ShootingSports webhook: ignoring unrecognised event', ['event' => $event]);

        // 204 (not 400) because a forward-compatible event SS adds later
        // should NOT cause SS to retry forever — we just don't know about it.
        return response('', 204);
    }

    /**
     * Timestamp must be within 5 minutes — spec §signature-recipe.
     * HMAC body separator is "." (not "\n") per the SS contract —
     * matches App\Services\Partners\PartnerSignature::compute() on
     * the Shooting Sports side.
     */
    protected function verifySignature(string $timestamp, string $signature, string $rawBody, string $secret): bool
    {
        if ($timestamp === '' || $signature === '') {
            return false;
        }

        if (! ctype_digit($timestamp)) {
            return false;
        }

        if (abs(time() - (int) $timestamp) > 300) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);

        return hash_equals($expected, $signature);
    }
}

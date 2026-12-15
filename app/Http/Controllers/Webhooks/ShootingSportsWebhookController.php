<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\CardCheckout;
use App\Services\Payments\CardPaymentSettler;
use App\Services\Payments\SettleResult;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Receives signed notifications from Shooting Sports when a partner checkout
 * is confirmed as paid.
 *
 * Signature scheme (spec §NotifyPartnerOfCheckout):
 *
 *  X-SS-Timestamp: unix seconds (must be within 5 minutes of now)
 *  X-SS-Signature: hex(hmac_sha256(timestamp + "." + rawBody, webhook_secret))
 *
 * On a bad signature or stale timestamp we return 401 — Shooting Sports backs
 * off and retries. On an unknown reference we return 200 and log — this is
 * a "stop retrying" signal because there's nothing we can do with a
 * checkout we don't know about (webhook_secret leaked and someone's forging,
 * or a cross-environment mix-up). On settler failure we return 500 so the
 * notification is retried per the SS backoff schedule.
 */
class ShootingSportsWebhookController extends Controller
{
    public function __construct(
        protected CardPaymentSettler $settler,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $secret = (string) config('services.shootingsports.webhook_secret', '');

        if ($secret === '') {
            Log::warning('ShootingSports webhook received but no secret configured; rejecting.');

            return response('', 503);
        }

        $timestamp = (string) $request->header('X-SS-Timestamp', '');
        $signature = (string) $request->header('X-SS-Signature', '');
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
        if ($event !== 'checkout.paid') {
            // Future events may arrive here (checkout.expired, say). We
            // acknowledge them so SS doesn't retry forever, and log for
            // forensics. Settlement only runs on checkout.paid.
            Log::info('ShootingSports webhook: ignoring non-paid event', ['event' => $event]);

            return response('', 200);
        }

        $reference = (string) ($payload['reference'] ?? '');
        $checkout = CardCheckout::query()->where('reference', $reference)->first();

        if ($checkout === null) {
            Log::warning('ShootingSports webhook for unknown reference; acknowledging', [
                'reference' => $reference,
            ]);

            return response('', 200);
        }

        try {
            $result = $this->settler->settle(
                checkout: $checkout,
                amountCents: (int) ($payload['amount_cents'] ?? 0),
                paystackReference: (string) ($payload['paystack_reference'] ?? ''),
                paidAt: CarbonImmutable::parse($payload['paid_at'] ?? now()),
            );
        } catch (Throwable $e) {
            Log::error('ShootingSports webhook settler threw', [
                'reference' => $reference,
                'exception' => $e->getMessage(),
            ]);

            // 500 so SS keeps retrying — the reconcile command is the
            // secondary safety net, not the primary one.
            return response('', 500);
        }

        // 200 is the right answer for all three legitimate outcomes:
        //  - Settled: work done.
        //  - AlreadySettled: duplicate notification, no work, no retry.
        //  - Mismatch: we logged + flagged; no useful retry possible since
        //    the amount won't change on SS's side.
        Log::info('ShootingSports webhook settled', [
            'reference' => $reference,
            'result' => $result->value,
        ]);

        return response('', 200);
    }

    /**
     * Timestamp must be within 5 minutes (900 s one way is too generous for
     * replay protection; 300 s matches the outbound-signing window in the
     * gateway and the spec's "within 5 minutes" requirement).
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

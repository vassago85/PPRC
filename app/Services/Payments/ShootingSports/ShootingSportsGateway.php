<?php

namespace App\Services\Payments\ShootingSports;

use App\Support\Payments\CardPayments;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * HTTP boundary to the Shooting Sports partner-checkout API.
 *
 * Signs every outbound request with the partner key_id + signing_secret and
 * returns typed DTOs. Callers never see a raw HTTP response — they get a
 * CardCheckoutResponse / CardCheckoutStatus back or a CardPaymentsUnavailable
 * exception that the UI can convert into "use EFT instead" copy.
 *
 * All retries + backoff live in the queue layer (NotifyPartnerOfCheckout on
 * the SS side; our reconcile command on this side). The gateway itself fails
 * fast so the member's click doesn't hang.
 */
class ShootingSportsGateway
{
    public function __construct() {}

    /**
     * Create a new checkout on Shooting Sports and return the pay URL. The
     * returned `CardCheckoutResponse::payUrl` is what the member should be
     * redirected to.
     *
     * Behaviour on repeated calls with the same reference mirrors the spec
     * (§Partner API behaviour, point 4):
     *  - pending with same amount: SS returns the existing checkout + payUrl.
     *  - paid: SS returns 409 `already_paid` — we throw CardPaymentsUnavailable
     *    so the UI tells the member "it's already paid, refresh the page".
     *  - amount differs: SS returns 409 `reference_conflict` — same handling.
     *
     * @throws CardPaymentsUnavailable when SS is unreachable, not configured,
     *                                 or refuses the checkout.
     */
    public function createCheckout(CardCheckoutRequest $request): CardCheckoutResponse
    {
        $this->assertConfigured();

        $response = $this->call('POST', '/api/partner/v1/checkouts', $request->toArray());

        if ($response === null) {
            throw CardPaymentsUnavailable::transport('request failed after retries');
        }

        if ($response->successful()) {
            return CardCheckoutResponse::fromArray($response->json());
        }

        $body = $response->json();
        $error = (string) ($body['error'] ?? 'unknown');
        $status = $response->status();

        // Shooting Sports splits soft-refusals by HTTP status:
        //   409 — reference-space conflicts the partner site has to resolve
        //         (already_paid, reference_conflict).
        //   422 — the payee (sub-org) isn't accepting money yet.
        // Anything else is a transport-class fault for our purposes.
        if ($status === 409 && $error === 'already_paid') {
            throw CardPaymentsUnavailable::alreadyPaid($request->reference);
        }

        if ($status === 409 && $error === 'reference_conflict') {
            throw CardPaymentsUnavailable::referenceConflict($request->reference);
        }

        if ($status === 422 && $error === 'payee_not_ready') {
            throw CardPaymentsUnavailable::payeeNotReady();
        }

        Log::warning('ShootingSports createCheckout failed', [
            'status' => $status,
            'body' => $body,
            'reference' => $request->reference,
        ]);

        throw CardPaymentsUnavailable::transport("Shooting Sports returned {$status}");
    }

    /**
     * Fetch the current state of a checkout. The return page calls this
     * straight away so a member who bounces back before the webhook arrives
     * still sees "Payment received". The reconcile command uses it as a
     * safety net for the same reason.
     *
     * Shooting Sports keys the GET on PPRC's partner reference — not on
     * their own public_token — so the path is just /api/partner/v1/checkouts/
     * {reference}. No query string. (The earlier contract used public_token
     * in the path with ?reference=…; that returned 404 for everyone.)
     *
     * @throws CardPaymentsUnavailable on transport failure. A 404 (checkout
     *                                 not found) returns null instead.
     */
    public function fetchCheckout(string $reference): ?CardCheckoutStatus
    {
        $this->assertConfigured();

        $path = '/api/partner/v1/checkouts/'.rawurlencode($reference);

        $response = $this->call('GET', $path, []);

        if ($response === null) {
            throw CardPaymentsUnavailable::transport('request failed after retries');
        }

        if ($response->status() === 404) {
            return null;
        }

        if (! $response->successful()) {
            Log::warning('ShootingSports fetchCheckout failed', [
                'status' => $response->status(),
                'body' => $response->json(),
                'reference' => $reference,
            ]);
            throw CardPaymentsUnavailable::transport("Shooting Sports returned {$response->status()}");
        }

        return CardCheckoutStatus::fromArray($response->json());
    }

    /**
     * Send a signed HTTP request to the partner API. Headers:
     *  - X-Partner-Key:       the public key_id
     *  - X-Partner-Timestamp: current unix seconds
     *  - X-Partner-Signature: hex(hmac_sha256(timestamp + "." + rawBody, signing_secret))
     *
     * The "." separator matches App\Services\Partners\PartnerSignature::compute()
     * on the Shooting Sports side. For GET requests the body is the empty
     * string, so the signature only covers the timestamp + "." — same shape
     * SS expects. Retries three
     * times with a 200ms gap so a single packet-loss blip on the WAN hop
     * doesn't force the member to re-click.
     */
    protected function call(string $method, string $path, array $body)
    {
        $cfg = config('services.shootingsports');
        $baseUrl = rtrim((string) $cfg['base_url'], '/');
        $keyId = (string) $cfg['key_id'];
        $signingSecret = (string) $cfg['signing_secret'];

        $rawBody = $method === 'GET' ? '' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$rawBody, $signingSecret);

        try {
            $req = Http::timeout(15)
                ->acceptJson()
                ->retry(3, 200, throw: false)
                ->withHeaders([
                    'X-Partner-Key' => $keyId,
                    'X-Partner-Timestamp' => $timestamp,
                    'X-Partner-Signature' => $signature,
                ]);

            return match ($method) {
                'GET' => $req->get($baseUrl.$path),
                'POST' => $req->withBody($rawBody, 'application/json')->post($baseUrl.$path),
                default => throw new \InvalidArgumentException("Unsupported method {$method}"),
            };
        } catch (ConnectionException|RequestException $e) {
            Log::warning('ShootingSports gateway transport error', [
                'method' => $method,
                'path' => $path,
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    protected function assertConfigured(): void
    {
        if (! CardPayments::enabled()) {
            throw CardPaymentsUnavailable::notConfigured();
        }
    }
}

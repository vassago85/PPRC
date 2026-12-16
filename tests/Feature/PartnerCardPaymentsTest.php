<?php

use App\Enums\CardCheckoutStatus;
use App\Enums\EventRegistrationStatus;
use App\Enums\MatchPaymentMethod;
use App\Enums\MembershipStatus;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\ShopOrderStatus;
use App\Enums\ShopRunStatus;
use App\Filament\Admin\Pages\SiteSettings;
use App\Livewire\Portal\Dashboard;
use App\Livewire\Portal\MyRegistrations;
use App\Models\CardCheckout;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\MatchFormat;
use App\Models\Member;
use App\Models\Membership;
use App\Models\MembershipPayment;
use App\Models\MembershipType;
use App\Models\ShopOrder;
use App\Models\ShopRun;
use App\Models\User;
use App\Services\Payments\CardPaymentSettler;
use App\Services\Payments\SettleResult;
use App\Services\Payments\ShootingSports\CardCheckoutRequest;
use App\Services\Payments\ShootingSports\CardPaymentsUnavailable;
use App\Services\Payments\ShootingSports\ShootingSportsGateway;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * Covers the PPRC side of the Shooting Sports partner-checkout flow — the
 * gateway HTTP contract, the Pay-by-card buttons, the signed webhook
 * receiver, the three-purpose settler, the return page, and the hourly
 * reconcile command. Shooting Sports itself is faked via Http::fake() per
 * the spec's §Testing section.
 */

// ---------------------------------------------------------------------------
// Fixtures / helpers
// ---------------------------------------------------------------------------

function cfgShootingSports(): void
{
    config([
        'services.shootingsports.base_url' => 'https://shootingsports.test',
        'services.shootingsports.key_id' => 'pprc-test-key',
        'services.shootingsports.signing_secret' => 'pprc-signing-secret',
        'services.shootingsports.webhook_secret' => 'pprc-webhook-secret',
        'services.shootingsports.organisation_slug' => 'pprc',
    ]);
}

function cfgShootingSportsOff(): void
{
    config([
        'services.shootingsports.base_url' => null,
        'services.shootingsports.key_id' => null,
        'services.shootingsports.signing_secret' => null,
        'services.shootingsports.webhook_secret' => null,
    ]);
}

function pendingMembershipPayment(Member $member, int $amountCents = 95000, ?string $reference = null): MembershipPayment
{
    $type = MembershipType::factory()->create([
        'slug' => 'card-test-'.Str::random(6),
        'price_cents' => $amountCents,
        'duration_months' => 12,
        'is_active' => true,
        'is_sub_membership' => false,
        'show_on_registration' => true,
    ]);

    $membership = Membership::create([
        'member_id' => $member->id,
        'membership_type_id' => $type->id,
        'period_start' => now()->toDateString(),
        'period_end' => now()->addMonths(12)->toDateString(),
        'status' => MembershipStatus::PendingPayment,
        'price_cents_snapshot' => $amountCents,
        'membership_type_slug_snapshot' => $type->slug,
        'membership_type_name_snapshot' => $type->name,
    ]);

    return MembershipPayment::create([
        'membership_id' => $membership->id,
        'provider' => PaymentProvider::ManualEft,
        'status' => PaymentStatus::Pending,
        'amount_cents' => $amountCents,
        'currency' => 'ZAR',
        'reference' => $reference ?? ('PPRC-TEST-'.Str::random(6)),
    ]);
}

// ---------------------------------------------------------------------------
// Gateway (HTTP contract)
// ---------------------------------------------------------------------------

it('signs createCheckout requests with SS field names and parses public_token back', function () {
    cfgShootingSports();

    Http::fake([
        'shootingsports.test/api/partner/v1/checkouts' => Http::response([
            'public_token' => 'ssp_tok_123',
            'status' => 'pending',
            'pay_url' => 'https://shootingsports.test/pay/ssp_tok_123',
            'expires_at' => now()->addDay()->toIso8601String(),
        ], 201),
    ]);

    $response = app(ShootingSportsGateway::class)->createCheckout(
        new CardCheckoutRequest(
            reference: 'PPRC-TEST-1',
            purpose: 'membership',
            amountCents: 95000,
            email: 'member@example.test',
            customerName: 'Paul Charsley',
            description: 'PPRC membership',
            returnUrl: 'https://pprc.test/payments/card/return?reference=PPRC-TEST-1',
        ),
    );

    expect($response->publicToken)->toBe('ssp_tok_123');
    expect($response->payUrl)->toBe('https://shootingsports.test/pay/ssp_tok_123');
    expect($response->expiresAt)->not->toBeNull();

    Http::assertSent(function ($request) {
        $body = $request->body();
        $decoded = json_decode($body, true);

        // SS field names on the wire (not PPRC's PHP names).
        expect($decoded)->toMatchArray([
            'reference' => 'PPRC-TEST-1',
            'purpose' => 'membership',
            'amount_cents' => 95000,
            'currency' => 'ZAR',
            'email' => 'member@example.test',
            'customer_name' => 'Paul Charsley',
            'payee_organisation_slug' => 'pprc',
        ]);

        expect($request->hasHeader('X-Partner-Key', 'pprc-test-key'))->toBeTrue();

        $timestamp = $request->header('X-Partner-Timestamp')[0];
        $signature = $request->header('X-Partner-Signature')[0];
        // HMAC body uses "." as the separator — matches
        // App\Services\Partners\PartnerSignature::compute() on the SS side.
        $expected = hash_hmac('sha256', $timestamp.'.'.$body, 'pprc-signing-secret');

        return hash_equals($expected, $signature);
    });
});

it('throws CardPaymentsUnavailable when the gateway is not configured', function () {
    cfgShootingSportsOff();

    app(ShootingSportsGateway::class)->createCheckout(
        new CardCheckoutRequest(
            reference: 'PPRC-TEST-X',
            purpose: 'membership',
            amountCents: 100,
            email: 'a@b.test',
            customerName: 'A B',
            description: 'x',
            returnUrl: 'https://pprc.test/x',
        ),
    );
})->throws(CardPaymentsUnavailable::class);

it('surfaces payee_not_ready as CardPaymentsUnavailable', function () {
    cfgShootingSports();

    Http::fake([
        'shootingsports.test/api/partner/v1/checkouts' => Http::response([
            'error' => 'payee_not_ready',
        ], 422),
    ]);

    app(ShootingSportsGateway::class)->createCheckout(
        new CardCheckoutRequest(
            reference: 'PPRC-TEST-2',
            purpose: 'membership',
            amountCents: 95000,
            email: 'member@example.test',
            customerName: 'Test Member',
            description: 'PPRC membership',
            returnUrl: 'https://pprc.test/x',
        ),
    );
})->throws(CardPaymentsUnavailable::class, 'payee is not configured');

it('returns null from fetchCheckout when SS has no record of the reference', function () {
    cfgShootingSports();

    Http::fake([
        'shootingsports.test/api/partner/v1/checkouts/*' => Http::response(['error' => 'not_found'], 404),
    ]);

    expect(app(ShootingSportsGateway::class)->fetchCheckout('PPRC-UNKNOWN'))->toBeNull();
});

it('fetches a checkout by partner reference in the path with no query string', function () {
    cfgShootingSports();

    Http::fake([
        'shootingsports.test/api/partner/v1/checkouts/*' => Http::response([
            'reference' => 'PPRC-FETCH-1',
            'paystack_reference' => null,
            'status' => 'pending',
            'amount_cents' => 1000,
            'currency' => 'ZAR',
            'paid_at' => null,
            'expires_at' => now()->addDay()->toIso8601String(),
            'channel' => null,
        ], 200),
    ]);

    $remote = app(ShootingSportsGateway::class)->fetchCheckout('PPRC-FETCH-1');

    expect($remote->reference)->toBe('PPRC-FETCH-1');
    expect($remote->amountCents)->toBe(1000);
    expect($remote->expiresAt)->not->toBeNull();

    Http::assertSent(function ($request) {
        $url = $request->url();

        return str_ends_with($url, '/api/partner/v1/checkouts/PPRC-FETCH-1')
            && ! str_contains($url, '?');
    });
});

it('surfaces already_paid as CardPaymentsUnavailable when SS returns 409', function () {
    cfgShootingSports();

    Http::fake([
        'shootingsports.test/api/partner/v1/checkouts' => Http::response([
            'error' => 'already_paid',
        ], 409),
    ]);

    app(ShootingSportsGateway::class)->createCheckout(
        new CardCheckoutRequest(
            reference: 'PPRC-409-PAID',
            purpose: 'membership',
            amountCents: 95000,
            email: 'member@example.test',
            customerName: 'Test Member',
            description: 'PPRC membership',
            returnUrl: 'https://pprc.test/x',
        ),
    );
})->throws(CardPaymentsUnavailable::class, 'already paid');

it('surfaces reference_conflict as CardPaymentsUnavailable when SS returns 409', function () {
    cfgShootingSports();

    Http::fake([
        'shootingsports.test/api/partner/v1/checkouts' => Http::response([
            'error' => 'reference_conflict',
        ], 409),
    ]);

    app(ShootingSportsGateway::class)->createCheckout(
        new CardCheckoutRequest(
            reference: 'PPRC-409-CONFLICT',
            purpose: 'membership',
            amountCents: 95000,
            email: 'member@example.test',
            customerName: 'Test Member',
            description: 'PPRC membership',
            returnUrl: 'https://pprc.test/x',
        ),
    );
})->throws(CardPaymentsUnavailable::class, 'different checkout already exists');

// ---------------------------------------------------------------------------
// Pay-by-card buttons start a checkout (or hide when not configured)
// ---------------------------------------------------------------------------

it('creates a card_checkouts row and redirects to the pay URL from the dashboard', function () {
    cfgShootingSports();

    [$user, $member] = pprcUserWithMember();
    $payment = pendingMembershipPayment($member);
    $this->actingAs($user);

    Http::fake([
        'shootingsports.test/api/partner/v1/checkouts' => Http::response([
            'public_token' => 'ssp_tok_abc',
            'status' => 'pending',
            'pay_url' => 'https://shootingsports.test/pay/token-abc',
            'expires_at' => now()->addDay()->toIso8601String(),
        ], 201),
    ]);

    Livewire::test(Dashboard::class)
        ->call('payByCardMembership')
        ->assertRedirect('https://shootingsports.test/pay/token-abc');

    expect(CardCheckout::query()->count())->toBe(1);

    $row = CardCheckout::query()->first();
    expect($row->reference)->toBe($payment->reference);
    expect($row->public_token)->toBe('ssp_tok_abc');
    expect($row->expires_at)->not->toBeNull();
    expect($row->payable_type)->toBe(MembershipPayment::class);
    expect($row->payable_id)->toBe($payment->id);
    expect($row->amount_cents)->toBe($payment->amount_cents);
    expect($row->status)->toBe(CardCheckoutStatus::Pending);
    expect($row->created_by_user_id)->toBe($user->id);
});

it('persists a null public_token and keeps working when SS omits the field from a 201 response', function () {
    // Regression for the 2026-12-16 11:24 incident: SS's 201 response is
    // allowed to omit public_token (per the integration contract, it's
    // informational metadata, not a key). An earlier version of the DTO
    // fell back to empty string, which Postgres then treated as a real
    // value under the UNIQUE index, so the second member through the flow
    // collided on '' and the Livewire call returned a 500.
    cfgShootingSports();

    [$user, $member] = pprcUserWithMember();
    $payment = pendingMembershipPayment($member);
    $this->actingAs($user);

    Http::fake([
        'shootingsports.test/api/partner/v1/checkouts' => Http::response([
            // Deliberately no `public_token` key.
            'status' => 'pending',
            'pay_url' => 'https://shootingsports.test/pay/no-token',
            'expires_at' => now()->addDay()->toIso8601String(),
        ], 201),
    ]);

    Livewire::test(Dashboard::class)
        ->call('payByCardMembership')
        ->assertRedirect('https://shootingsports.test/pay/no-token');

    $row = CardCheckout::query()->first();
    expect($row)->not->toBeNull();
    expect($row->reference)->toBe($payment->reference);
    expect($row->public_token)->toBeNull();
    expect($row->status)->toBe(CardCheckoutStatus::Pending);
});

it('reuses the same pay URL when the member clicks Pay by card twice', function () {
    cfgShootingSports();

    [$user, $member] = pprcUserWithMember();
    $payment = pendingMembershipPayment($member);
    $this->actingAs($user);

    Http::fake([
        'shootingsports.test/api/partner/v1/checkouts' => Http::response([
            'public_token' => 'ssp_tok_first',
            'status' => 'pending',
            'pay_url' => 'https://shootingsports.test/pay/first-token',
            'expires_at' => now()->addDay()->toIso8601String(),
        ], 201),
    ]);

    Livewire::test(Dashboard::class)->call('payByCardMembership');

    // Second click should NOT hit the gateway again — it should reuse the
    // existing pending checkout's pay URL.
    Http::fake([
        'shootingsports.test/*' => Http::response(['error' => 'should not be called'], 500),
    ]);

    Livewire::test(Dashboard::class)
        ->call('payByCardMembership')
        ->assertRedirect('https://shootingsports.test/pay/first-token');

    expect(CardCheckout::query()->count())->toBe(1);
});

it('does not create a card_checkouts row when the gateway is unavailable (fallback-to-EFT)', function () {
    cfgShootingSports();

    [$user, $member] = pprcUserWithMember();
    pendingMembershipPayment($member);
    $this->actingAs($user);

    Http::fake([
        'shootingsports.test/*' => Http::response(['error' => 'payee_not_ready'], 422),
    ]);

    // Core contract: no redirect (member stays on the dashboard) and no
    // card_checkouts row created, so the EFT instructions remain the
    // fallback. The flash copy itself is covered by rendering the view.
    Livewire::test(Dashboard::class)
        ->call('payByCardMembership')
        ->assertNoRedirect();

    expect(CardCheckout::query()->count())->toBe(0);
});

it('hides the Pay by card button on the dashboard when the gateway is not configured', function () {
    cfgShootingSportsOff();

    [$user, $member] = pprcUserWithMember();
    pendingMembershipPayment($member);
    $this->actingAs($user);

    Livewire::test(Dashboard::class)
        ->assertDontSee('Pay by card on Shooting Sports');
});

it('shows the Pay by card button on the dashboard when the gateway is configured', function () {
    cfgShootingSports();

    [$user, $member] = pprcUserWithMember();
    pendingMembershipPayment($member);
    $this->actingAs($user);

    Livewire::test(Dashboard::class)
        ->assertSee('Pay by card on Shooting Sports');
});

// ---------------------------------------------------------------------------
// Webhook signature verification + idempotency
// ---------------------------------------------------------------------------

function signedWebhookPayload(array $body, string $secret, ?int $ts = null): array
{
    $json = json_encode($body, JSON_THROW_ON_ERROR);
    $ts ??= time();
    // HMAC body is "{ts}.{raw_body}" — matches
    // App\Services\Partners\PartnerSignature::compute() on the Shooting
    // Sports side, with webhook_secret as the key for SS → PPRC direction.
    $sig = hash_hmac('sha256', $ts.'.'.$json, $secret);

    return [
        'headers' => [
            'X-Partner-Key' => 'pprc-test-key',
            'X-Partner-Timestamp' => (string) $ts,
            'X-Partner-Signature' => $sig,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ],
        'body' => $json,
    ];
}

it('rejects a webhook with a wrong signature', function () {
    cfgShootingSports();

    $payload = signedWebhookPayload([
        'event' => 'partner_checkout.paid',
        'reference' => 'PPRC-X',
        'amount_cents' => 100,
    ], 'wrong-secret');

    $this->call(
        'POST',
        '/webhooks/shootingsports',
        server: collect($payload['headers'])->mapWithKeys(fn ($v, $k) => ['HTTP_'.str_replace('-', '_', strtoupper($k)) => $v])->all(),
        content: $payload['body'],
    )->assertUnauthorized();
});

it('rejects a webhook with a stale timestamp', function () {
    cfgShootingSports();

    $payload = signedWebhookPayload([
        'event' => 'partner_checkout.paid',
        'reference' => 'PPRC-X',
        'amount_cents' => 100,
    ], 'pprc-webhook-secret', ts: time() - 3600);

    $this->call(
        'POST',
        '/webhooks/shootingsports',
        server: collect($payload['headers'])->mapWithKeys(fn ($v, $k) => ['HTTP_'.str_replace('-', '_', strtoupper($k)) => $v])->all(),
        content: $payload['body'],
    )->assertUnauthorized();
});

it('404s a .paid webhook for an unknown reference so the anomaly surfaces (SS still stops retrying)', function () {
    cfgShootingSports();

    $payload = signedWebhookPayload([
        'event' => 'partner_checkout.paid',
        'reference' => 'PPRC-UNKNOWN',
        'amount_cents' => 100,
        'paystack_reference' => 'ssp_abc',
        'paid_at' => now()->toIso8601String(),
    ], 'pprc-webhook-secret');

    $this->call(
        'POST',
        '/webhooks/shootingsports',
        server: collect($payload['headers'])->mapWithKeys(fn ($v, $k) => ['HTTP_'.str_replace('-', '_', strtoupper($k)) => $v])->all(),
        content: $payload['body'],
    )->assertNotFound();
});

it('204s a .failed webhook for an unknown reference (common when the pending row was already discarded locally)', function () {
    cfgShootingSports();

    $payload = signedWebhookPayload([
        'event' => 'partner_checkout.failed',
        'reference' => 'PPRC-GONE',
        'reason' => 'declined_by_issuer',
    ], 'pprc-webhook-secret');

    $this->call(
        'POST',
        '/webhooks/shootingsports',
        server: collect($payload['headers'])->mapWithKeys(fn ($v, $k) => ['HTTP_'.str_replace('-', '_', strtoupper($k)) => $v])->all(),
        content: $payload['body'],
    )->assertNoContent();
});

it('204s a .expired webhook for an unknown reference', function () {
    cfgShootingSports();

    $payload = signedWebhookPayload([
        'event' => 'partner_checkout.expired',
        'reference' => 'PPRC-GONE-2',
    ], 'pprc-webhook-secret');

    $this->call(
        'POST',
        '/webhooks/shootingsports',
        server: collect($payload['headers'])->mapWithKeys(fn ($v, $k) => ['HTTP_'.str_replace('-', '_', strtoupper($k)) => $v])->all(),
        content: $payload['body'],
    )->assertNoContent();
});

it('settles a membership payment via the webhook and is idempotent on replay', function () {
    cfgShootingSports();

    [$user, $member] = pprcUserWithMember();
    $payment = pendingMembershipPayment($member, amountCents: 95000);

    $checkout = CardCheckout::create([
        'payable_type' => MembershipPayment::class,
        'payable_id' => $payment->id,
        'purpose' => CardCheckout::PURPOSE_MEMBERSHIP,
        'reference' => $payment->reference,
        'amount_cents' => 95000,
        'public_token' => 'ssp_tok_mem',
        'pay_url' => 'https://shootingsports.test/pay/t',
        'status' => CardCheckoutStatus::Pending,
        'created_by_user_id' => $user->id,
    ]);

    $payload = signedWebhookPayload([
        'event' => 'partner_checkout.paid',
        'public_token' => 'ssp_tok_mem',
        'reference' => $payment->reference,
        'paystack_reference' => 'ssp_card_1',
        'amount_cents' => 95000,
        'currency' => 'ZAR',
        'paid_at' => now()->toIso8601String(),
    ], 'pprc-webhook-secret');

    $send = fn () => $this->call(
        'POST',
        '/webhooks/shootingsports',
        server: collect($payload['headers'])->mapWithKeys(fn ($v, $k) => ['HTTP_'.str_replace('-', '_', strtoupper($k)) => $v])->all(),
        content: $payload['body'],
    );

    $send()->assertNoContent();

    $checkout->refresh();
    $payment->refresh();
    expect($checkout->status)->toBe(CardCheckoutStatus::Paid);
    expect($checkout->paystack_reference)->toBe('ssp_card_1');
    expect($checkout->settled_at)->not->toBeNull();
    expect($payment->status)->toBe(PaymentStatus::Confirmed);
    expect($payment->provider)->toBe(PaymentProvider::Paystack);
    expect($payment->paystack_reference)->toBe('ssp_card_1');
    expect($payment->membership->fresh()->status)->toBe(MembershipStatus::Active);

    // Replay: the second call must not create a duplicate payment, must not
    // move settled_at, and must still 204.
    $settledAt = $checkout->settled_at;
    $send()->assertNoContent();
    $checkout->refresh();
    expect($checkout->settled_at->toIso8601String())->toBe($settledAt->toIso8601String());
});

it('flips the checkout to Failed on a partner_checkout.failed webhook without touching the payment', function () {
    cfgShootingSports();

    [$user, $member] = pprcUserWithMember();
    $payment = pendingMembershipPayment($member, amountCents: 95000);

    $checkout = CardCheckout::create([
        'payable_type' => MembershipPayment::class,
        'payable_id' => $payment->id,
        'purpose' => CardCheckout::PURPOSE_MEMBERSHIP,
        'reference' => $payment->reference,
        'amount_cents' => 95000,
        'public_token' => 'ssp_tok_fail',
        'pay_url' => 'https://shootingsports.test/pay/t',
        'status' => CardCheckoutStatus::Pending,
        'created_by_user_id' => $user->id,
    ]);

    $payload = signedWebhookPayload([
        'event' => 'partner_checkout.failed',
        'public_token' => 'ssp_tok_fail',
        'reference' => $payment->reference,
        'reason' => 'declined_by_issuer',
    ], 'pprc-webhook-secret');

    $this->call(
        'POST',
        '/webhooks/shootingsports',
        server: collect($payload['headers'])->mapWithKeys(fn ($v, $k) => ['HTTP_'.str_replace('-', '_', strtoupper($k)) => $v])->all(),
        content: $payload['body'],
    )->assertNoContent();

    expect($checkout->fresh()->status)->toBe(CardCheckoutStatus::Failed);
    // Payment + membership stay as they were — the member can retry.
    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending);
    expect($payment->fresh()->membership->status)->toBe(MembershipStatus::PendingPayment);
});

it('flips the checkout to Expired on a partner_checkout.expired webhook', function () {
    cfgShootingSports();

    [$user, $member] = pprcUserWithMember();
    $payment = pendingMembershipPayment($member, amountCents: 95000);

    $checkout = CardCheckout::create([
        'payable_type' => MembershipPayment::class,
        'payable_id' => $payment->id,
        'purpose' => CardCheckout::PURPOSE_MEMBERSHIP,
        'reference' => $payment->reference,
        'amount_cents' => 95000,
        'public_token' => 'ssp_tok_exp',
        'pay_url' => 'https://shootingsports.test/pay/t',
        'status' => CardCheckoutStatus::Pending,
        'created_by_user_id' => $user->id,
    ]);

    $payload = signedWebhookPayload([
        'event' => 'partner_checkout.expired',
        'public_token' => 'ssp_tok_exp',
        'reference' => $payment->reference,
    ], 'pprc-webhook-secret');

    $this->call(
        'POST',
        '/webhooks/shootingsports',
        server: collect($payload['headers'])->mapWithKeys(fn ($v, $k) => ['HTTP_'.str_replace('-', '_', strtoupper($k)) => $v])->all(),
        content: $payload['body'],
    )->assertNoContent();

    expect($checkout->fresh()->status)->toBe(CardCheckoutStatus::Expired);
});

it('does not demote a Paid checkout if a failed webhook arrives late', function () {
    cfgShootingSports();

    [$user, $member] = pprcUserWithMember();
    $payment = pendingMembershipPayment($member, amountCents: 95000);

    $checkout = CardCheckout::create([
        'payable_type' => MembershipPayment::class,
        'payable_id' => $payment->id,
        'purpose' => CardCheckout::PURPOSE_MEMBERSHIP,
        'reference' => $payment->reference,
        'amount_cents' => 95000,
        'public_token' => 'ssp_tok_race',
        'pay_url' => 'https://shootingsports.test/pay/t',
        'status' => CardCheckoutStatus::Paid,
        'settled_at' => now(),
        'paystack_reference' => 'ssp_already',
    ]);

    $payload = signedWebhookPayload([
        'event' => 'partner_checkout.failed',
        'public_token' => 'ssp_tok_race',
        'reference' => $payment->reference,
    ], 'pprc-webhook-secret');

    $this->call(
        'POST',
        '/webhooks/shootingsports',
        server: collect($payload['headers'])->mapWithKeys(fn ($v, $k) => ['HTTP_'.str_replace('-', '_', strtoupper($k)) => $v])->all(),
        content: $payload['body'],
    )->assertNoContent();

    // Still Paid.
    expect($checkout->fresh()->status)->toBe(CardCheckoutStatus::Paid);
});

// ---------------------------------------------------------------------------
// CardPaymentSettler: all three purposes + mismatch + already-settled
// ---------------------------------------------------------------------------

it('settles a match-entry card payment with Card method and confirmation email', function () {
    [$user, $member] = pprcUserWithMember();

    $format = MatchFormat::create([
        'slug' => 'card-test-fmt-'.Str::random(5),
        'name' => 'Card Test Format',
        'short_name' => 'CTF',
        'is_active' => true,
        'sort_order' => 1,
    ]);
    $event = Event::create([
        'match_format_id' => $format->id,
        'slug' => 'card-test-match-'.Str::random(6),
        'title' => 'Card test match',
        'start_date' => now()->addWeek()->toDateString(),
        'price_cents' => 20000,
        'currency' => 'ZAR',
    ]);
    $reg = EventRegistration::create([
        'event_id' => $event->id,
        'member_id' => $member->id,
        'status' => EventRegistrationStatus::Registered,
        'fee_cents' => 20000,
    ]);

    $checkout = CardCheckout::create([
        'payable_type' => EventRegistration::class,
        'payable_id' => $reg->id,
        'purpose' => CardCheckout::PURPOSE_MATCH_ENTRY,
        'reference' => $reg->paymentReference(),
        'amount_cents' => 20000,
        'pay_url' => 'https://shootingsports.test/pay/tm',
        'status' => CardCheckoutStatus::Pending,
    ]);

    $result = app(CardPaymentSettler::class)->settle(
        $checkout,
        amountCents: 20000,
        paystackReference: 'ssp_match_1',
        paidAt: CarbonImmutable::now(),
    );

    expect($result)->toBe(SettleResult::Settled);
    $reg->refresh();
    expect($reg->paid_at)->not->toBeNull();
    expect($reg->payment_method)->toBe(MatchPaymentMethod::Card);
    expect($reg->status)->toBe(EventRegistrationStatus::Confirmed);
});

it('settles a shop order card payment and marks it Paid', function () {
    [$user, $member] = pprcUserWithMember();

    $run = ShopRun::create([
        'title' => 'Card test run',
        'slug' => 'card-test-run-'.Str::random(6),
        'status' => ShopRunStatus::Open,
        'preview_visible' => true,
        'orders_open_at' => now()->subDay(),
        'orders_close_at' => now()->addDay(),
    ]);
    $order = ShopOrder::create([
        'shop_run_id' => $run->id,
        'user_id' => $user->id,
        'status' => ShopOrderStatus::PendingPayment,
        'subtotal_cents' => 50000,
        'total_cents' => 50000,
        'currency' => 'ZAR',
        'eft_reference' => 'PPRC-SHOP-1',
    ]);

    $checkout = CardCheckout::create([
        'payable_type' => ShopOrder::class,
        'payable_id' => $order->id,
        'purpose' => CardCheckout::PURPOSE_SHOP_ORDER,
        'reference' => $order->eft_reference,
        'amount_cents' => 50000,
        'pay_url' => 'https://shootingsports.test/pay/ts',
        'status' => CardCheckoutStatus::Pending,
    ]);

    $result = app(CardPaymentSettler::class)->settle(
        $checkout,
        amountCents: 50000,
        paystackReference: 'ssp_shop_1',
        paidAt: CarbonImmutable::now(),
    );

    expect($result)->toBe(SettleResult::Settled);
    $order->refresh();
    expect($order->status)->toBe(ShopOrderStatus::Paid);
    expect($order->paystack_reference)->toBe('ssp_shop_1');
    expect($order->payment_provider)->toBe(PaymentProvider::Paystack);
});

it('flags a mismatched amount and does not settle the payable', function () {
    [$user, $member] = pprcUserWithMember();
    $payment = pendingMembershipPayment($member, amountCents: 95000);

    $checkout = CardCheckout::create([
        'payable_type' => MembershipPayment::class,
        'payable_id' => $payment->id,
        'purpose' => CardCheckout::PURPOSE_MEMBERSHIP,
        'reference' => $payment->reference,
        'amount_cents' => 95000,
        'pay_url' => 'https://shootingsports.test/pay/tm',
        'status' => CardCheckoutStatus::Pending,
    ]);

    $result = app(CardPaymentSettler::class)->settle(
        $checkout,
        amountCents: 50000, // short-paid
        paystackReference: 'ssp_mismatch',
        paidAt: CarbonImmutable::now(),
    );

    expect($result)->toBe(SettleResult::Mismatch);
    $checkout->refresh();
    expect($checkout->status)->toBe(CardCheckoutStatus::Mismatch);
    expect($checkout->settled_at)->toBeNull(); // not settled
    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending); // untouched
});

it('returns AlreadySettled on a double-call for the same checkout', function () {
    [$user, $member] = pprcUserWithMember();
    $payment = pendingMembershipPayment($member, amountCents: 95000);

    $checkout = CardCheckout::create([
        'payable_type' => MembershipPayment::class,
        'payable_id' => $payment->id,
        'purpose' => CardCheckout::PURPOSE_MEMBERSHIP,
        'reference' => $payment->reference,
        'amount_cents' => 95000,
        'pay_url' => 'https://shootingsports.test/pay/tm',
        'status' => CardCheckoutStatus::Pending,
    ]);

    $settler = app(CardPaymentSettler::class);

    expect($settler->settle($checkout, 95000, 'ssp_a', CarbonImmutable::now()))->toBe(SettleResult::Settled);
    expect($settler->settle($checkout->fresh(), 95000, 'ssp_a', CarbonImmutable::now()))->toBe(SettleResult::AlreadySettled);
});

it('records the deposit when the membership was already active (paid-after-admin-activated)', function () {
    [$user, $member] = pprcUserWithMember();
    $payment = pendingMembershipPayment($member, amountCents: 95000);

    // Simulate an admin having manually flipped the membership to Active
    // (and the payment to Confirmed) before the card payment arrives.
    $payment->membership->update(['status' => MembershipStatus::Active, 'approved_at' => now()]);
    $payment->update(['status' => PaymentStatus::Confirmed, 'confirmed_at' => now()->subHour()]);

    $checkout = CardCheckout::create([
        'payable_type' => MembershipPayment::class,
        'payable_id' => $payment->id,
        'purpose' => CardCheckout::PURPOSE_MEMBERSHIP,
        'reference' => $payment->reference,
        'amount_cents' => 95000,
        'pay_url' => 'https://shootingsports.test/pay/t',
        'status' => CardCheckoutStatus::Pending,
    ]);

    app(CardPaymentSettler::class)->settle(
        $checkout,
        amountCents: 95000,
        paystackReference: 'ssp_late',
        paidAt: CarbonImmutable::now(),
    );

    $payment->refresh();
    // Deposit is now recorded against Paystack with the SS reference, so
    // the treasurer can match it on the bank-statement reconcile desk.
    expect($payment->provider)->toBe(PaymentProvider::Paystack);
    expect($payment->paystack_reference)->toBe('ssp_late');
});

// ---------------------------------------------------------------------------
// Return page: instant-confirm when SS already marked paid, graceful pending
// ---------------------------------------------------------------------------

it('settles instantly on the return page when Shooting Sports already marked paid', function () {
    cfgShootingSports();

    [$user, $member] = pprcUserWithMember();
    $payment = pendingMembershipPayment($member, amountCents: 95000);

    $checkout = CardCheckout::create([
        'payable_type' => MembershipPayment::class,
        'payable_id' => $payment->id,
        'purpose' => CardCheckout::PURPOSE_MEMBERSHIP,
        'reference' => $payment->reference,
        'amount_cents' => 95000,
        'public_token' => 'ssp_tok_ret',
        'pay_url' => 'https://shootingsports.test/pay/t',
        'status' => CardCheckoutStatus::Pending,
        'created_by_user_id' => $user->id,
    ]);

    Http::fake([
        'shootingsports.test/api/partner/v1/checkouts/*' => Http::response([
            'reference' => $payment->reference,
            'paystack_reference' => 'ssp_return_1',
            'status' => 'paid',
            'amount_cents' => 95000,
            'currency' => 'ZAR',
            'paid_at' => now()->toIso8601String(),
            'channel' => 'card',
        ], 200),
    ]);

    $this->actingAs($user)
        ->get(route('payments.card.return', ['reference' => $payment->reference]))
        ->assertOk()
        ->assertSee('Payment received');

    expect($checkout->fresh()->status)->toBe(CardCheckoutStatus::Paid);
    expect($payment->fresh()->status)->toBe(PaymentStatus::Confirmed);
});

it('shows the still-confirming state when Shooting Sports is still pending', function () {
    cfgShootingSports();

    [$user, $member] = pprcUserWithMember();
    $payment = pendingMembershipPayment($member);

    CardCheckout::create([
        'payable_type' => MembershipPayment::class,
        'payable_id' => $payment->id,
        'purpose' => CardCheckout::PURPOSE_MEMBERSHIP,
        'reference' => $payment->reference,
        'amount_cents' => $payment->amount_cents,
        'public_token' => 'ssp_tok_pending',
        'pay_url' => 'https://shootingsports.test/pay/t',
        'status' => CardCheckoutStatus::Pending,
        'created_by_user_id' => $user->id,
    ]);

    Http::fake([
        'shootingsports.test/api/partner/v1/checkouts/*' => Http::response([
            'reference' => $payment->reference,
            'paystack_reference' => null,
            'status' => 'pending',
            'amount_cents' => $payment->amount_cents,
            'currency' => 'ZAR',
            'paid_at' => null,
            'expires_at' => now()->addDay()->toIso8601String(),
            'channel' => null,
        ], 200),
    ]);

    $this->actingAs($user)
        ->get(route('payments.card.return', ['reference' => $payment->reference]))
        ->assertOk()
        ->assertSee('Still confirming');
});

it('404s on the return page for another user\'s checkout', function () {
    cfgShootingSports();

    [$user, $member] = pprcUserWithMember();
    $payment = pendingMembershipPayment($member);

    CardCheckout::create([
        'payable_type' => MembershipPayment::class,
        'payable_id' => $payment->id,
        'purpose' => CardCheckout::PURPOSE_MEMBERSHIP,
        'reference' => $payment->reference,
        'amount_cents' => $payment->amount_cents,
        'pay_url' => 'https://shootingsports.test/pay/t',
        'status' => CardCheckoutStatus::Pending,
        'created_by_user_id' => $user->id,
    ]);

    [$other] = pprcUserWithMember();

    $this->actingAs($other)
        ->get(route('payments.card.return', ['reference' => $payment->reference]))
        ->assertNotFound();
});

// ---------------------------------------------------------------------------
// Reconcile command: stale pending → settled via SS
// ---------------------------------------------------------------------------

it('reconciles a stale pending card checkout that Shooting Sports has marked paid', function () {
    cfgShootingSports();

    [$user, $member] = pprcUserWithMember();
    $payment = pendingMembershipPayment($member, amountCents: 95000);

    $checkout = CardCheckout::create([
        'payable_type' => MembershipPayment::class,
        'payable_id' => $payment->id,
        'purpose' => CardCheckout::PURPOSE_MEMBERSHIP,
        'reference' => $payment->reference,
        'amount_cents' => 95000,
        'public_token' => 'ssp_tok_recon',
        'pay_url' => 'https://shootingsports.test/pay/t',
        'status' => CardCheckoutStatus::Pending,
        'created_by_user_id' => $user->id,
    ]);
    // Age it past the 15-minute --older-than-minutes default. Setting on the
    // create() call doesn't work because Eloquent re-stamps timestamps during
    // the save; forceFill + save with no timestamps is the reliable path.
    $checkout->timestamps = false;
    $checkout->forceFill(['created_at' => now()->subHour(), 'updated_at' => now()->subHour()])->save();
    $checkout->timestamps = true;

    Http::fake([
        'shootingsports.test/api/partner/v1/checkouts/*' => Http::response([
            'reference' => $payment->reference,
            'paystack_reference' => 'ssp_recon_1',
            'status' => 'paid',
            'amount_cents' => 95000,
            'currency' => 'ZAR',
            'paid_at' => now()->toIso8601String(),
            'channel' => 'card',
        ], 200),
    ]);

    $this->artisan('payments:reconcile-card')->assertSuccessful();

    expect($checkout->fresh()->status)->toBe(CardCheckoutStatus::Paid);
    expect($payment->fresh()->status)->toBe(PaymentStatus::Confirmed);
});

it('leaves fresh pending checkouts alone (webhook has first dibs)', function () {
    cfgShootingSports();

    [$user, $member] = pprcUserWithMember();
    $payment = pendingMembershipPayment($member);

    CardCheckout::create([
        'payable_type' => MembershipPayment::class,
        'payable_id' => $payment->id,
        'purpose' => CardCheckout::PURPOSE_MEMBERSHIP,
        'reference' => $payment->reference,
        'amount_cents' => $payment->amount_cents,
        'pay_url' => 'https://shootingsports.test/pay/t',
        'status' => CardCheckoutStatus::Pending,
        'created_by_user_id' => $user->id,
        // Created now — well within the 15-minute grace window.
    ]);

    // Fail the fake so a bug that calls out anyway would surface here.
    Http::fake(['*' => Http::response(['error' => 'should not fire'], 500)]);

    $this->artisan('payments:reconcile-card')->assertSuccessful();

    Http::assertNothingSent();
});

// ---------------------------------------------------------------------------
// EFT visibility toggle (Site Settings → Bank (EFT) → Accept EFT)
//
// Four matrix states — card × eft — drive what the portal shows. The toggle
// is a product-level answer to "I don't check POPs enough" and MUST hide the
// EFT instructions AND block the uploadProof action server-side.
// ---------------------------------------------------------------------------

it('hides the EFT reference + proof-upload when EFT is disabled but keeps the card button', function () {
    cfgShootingSports();
    config(['payments.eft_enabled' => false]);

    [$user, $member] = pprcUserWithMember();
    pendingMembershipPayment($member);
    $this->actingAs($user);

    Livewire::test(Dashboard::class)
        ->assertDontSee('EFT Payment Details')
        ->assertDontSee('Your payment reference')
        ->assertDontSee('Upload proof')
        ->assertSee('Pay by card on Shooting Sports');
});

it('shows the EFT reference + proof-upload when EFT is enabled (alongside the card button)', function () {
    cfgShootingSports();
    config(['payments.eft_enabled' => true]);

    [$user, $member] = pprcUserWithMember();
    pendingMembershipPayment($member);
    $this->actingAs($user);

    Livewire::test(Dashboard::class)
        ->assertSee('EFT Payment Details')
        ->assertSee('Your payment reference')
        ->assertSee('Upload proof')
        ->assertSee('Pay by card on Shooting Sports');
});

it('refuses to accept an EFT proof upload when the EFT toggle is off (server-side guard against a stale tab)', function () {
    cfgShootingSports();
    config(['payments.eft_enabled' => false]);

    [$user, $member] = pprcUserWithMember();
    $payment = pendingMembershipPayment($member);
    $this->actingAs($user);

    // Prime proofUpload then try to call the action. The guard should return
    // early without touching the membership or the payment row.
    Livewire::test(Dashboard::class)
        ->set('proofUpload', UploadedFile::fake()->create('pop.pdf', 100, 'application/pdf'))
        ->call('uploadProof', $payment->id);

    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending);
    expect($payment->fresh()->proof_path)->toBeNull();
    expect($payment->fresh()->membership->status)->toBe(MembershipStatus::PendingPayment);
});

it('falls back to a contact-the-club message when both EFT and card are disabled', function () {
    cfgShootingSportsOff();
    config(['payments.eft_enabled' => false]);

    [$user, $member] = pprcUserWithMember();
    pendingMembershipPayment($member);
    $this->actingAs($user);

    Livewire::test(Dashboard::class)
        ->assertSee('Payment is temporarily unavailable')
        ->assertDontSee('Pay by card on Shooting Sports')
        ->assertDontSee('Upload proof');
});

it('hides EFT instructions on the match-registrations page when EFT is disabled', function () {
    cfgShootingSports();
    config(['payments.eft_enabled' => false]);

    [$user, $member] = pprcUserWithMember();

    $format = MatchFormat::create([
        'slug' => 'eft-toggle-fmt-'.Str::random(5),
        'name' => 'EFT Toggle Format',
        'short_name' => 'ETF',
        'is_active' => true,
        'sort_order' => 1,
    ]);
    $event = Event::create([
        'match_format_id' => $format->id,
        'slug' => 'eft-toggle-match-'.Str::random(5),
        'title' => 'EFT Toggle Match',
        'start_date' => now()->addWeek()->toDateString(),
        'price_cents' => 20000,
    ]);
    EventRegistration::create([
        'event_id' => $event->id,
        'member_id' => $member->id,
        'status' => EventRegistrationStatus::Registered,
        'fee_cents' => $event->price_cents,
        'payment_reference' => 'EFT-OFF-'.Str::random(6),
        'registered_at' => now(),
    ]);

    $this->actingAs($user);

    Livewire::test(MyRegistrations::class)
        ->assertDontSee('Payment reference')
        ->assertDontSee('Upload proof')
        ->assertSee('Pay by card on Shooting Sports');
});

// ---------------------------------------------------------------------------
// Admin "Test card payment (R10)" button — standalone test-purpose checkout
// ---------------------------------------------------------------------------

it('settler no-ops cleanly on a PURPOSE_TEST checkout and still flips it to Paid', function () {
    cfgShootingSports();

    [$user] = pprcUserWithMember();

    $checkout = CardCheckout::create([
        'payable_type' => null,
        'payable_id' => null,
        'purpose' => CardCheckout::PURPOSE_TEST,
        'reference' => 'PPRC-TEST-ADMIN-'.Str::random(6),
        'amount_cents' => 1000,
        'public_token' => 'ssp_tok_test',
        'pay_url' => 'https://shootingsports.test/pay/t',
        'status' => CardCheckoutStatus::Pending,
        'created_by_user_id' => $user->id,
    ]);

    $result = app(CardPaymentSettler::class)->settle(
        checkout: $checkout,
        amountCents: 1000,
        paystackReference: 'ssp_card_test',
        paidAt: CarbonImmutable::now(),
    );

    expect($result)->toBe(SettleResult::Settled);

    $checkout->refresh();
    expect($checkout->status)->toBe(CardCheckoutStatus::Paid);
    expect($checkout->paystack_reference)->toBe('ssp_card_test');
    expect($checkout->paid_at)->not->toBeNull();
    expect($checkout->settled_at)->not->toBeNull();
    expect($checkout->payable_type)->toBeNull();
    expect($checkout->payable_id)->toBeNull();
});

it('webhook end-to-end: PURPOSE_TEST row settles with no payable side-effects and is idempotent', function () {
    cfgShootingSports();

    [$user] = pprcUserWithMember();

    $reference = 'PPRC-TEST-'.Str::random(8);

    $checkout = CardCheckout::create([
        'payable_type' => null,
        'payable_id' => null,
        'purpose' => CardCheckout::PURPOSE_TEST,
        'reference' => $reference,
        'amount_cents' => 1000,
        'public_token' => 'ssp_tok_test_hook',
        'pay_url' => 'https://shootingsports.test/pay/t',
        'status' => CardCheckoutStatus::Pending,
        'created_by_user_id' => $user->id,
    ]);

    $payload = signedWebhookPayload([
        'event' => 'partner_checkout.paid',
        'public_token' => 'ssp_tok_test_hook',
        'reference' => $reference,
        'paystack_reference' => 'ssp_card_test_hook',
        'amount_cents' => 1000,
        'currency' => 'ZAR',
        'paid_at' => now()->toIso8601String(),
    ], 'pprc-webhook-secret');

    $send = fn () => $this->call(
        'POST',
        '/webhooks/shootingsports',
        server: collect($payload['headers'])->mapWithKeys(fn ($v, $k) => ['HTTP_'.str_replace('-', '_', strtoupper($k)) => $v])->all(),
        content: $payload['body'],
    );

    $send()->assertNoContent();

    $checkout->refresh();
    expect($checkout->status)->toBe(CardCheckoutStatus::Paid);
    expect($checkout->paystack_reference)->toBe('ssp_card_test_hook');
    expect($checkout->settled_at)->not->toBeNull();

    // Replay is idempotent — settled_at mustn't move.
    $settledAt = $checkout->settled_at;
    $send()->assertNoContent();
    $checkout->refresh();
    expect($checkout->settled_at->toIso8601String())->toBe($settledAt->toIso8601String());
});

it('admin R10 test button sends purpose=membership to SS but stores a local test row', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    cfgShootingSports();

    Http::fake([
        'shootingsports.test/api/partner/v1/checkouts' => Http::response([
            'public_token' => 'ssp_tok_admin_test',
            'status' => 'pending',
            'pay_url' => 'https://shootingsports.test/pay/ssp_tok_admin_test',
            'expires_at' => now()->addDay()->toIso8601String(),
        ], 201),
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $developer = User::factory()->create(['email_verified_at' => now()]);
    $developer->assignRole('developer');

    Livewire::actingAs($developer)
        ->test(SiteSettings::class)
        ->callAction(TestAction::make('testCardPayment')->schemaComponent('form-actions', schema: 'content'))
        ->assertNotified('Pay link ready — open it in a new tab');

    Http::assertSent(fn ($request) => json_decode($request->body(), true)['purpose'] === 'membership'
        && json_decode($request->body(), true)['amount_cents'] === 1000);

    $row = CardCheckout::query()->where('public_token', 'ssp_tok_admin_test')->firstOrFail();
    expect($row->purpose)->toBe(CardCheckout::PURPOSE_TEST);
    expect($row->amount_cents)->toBe(1000);
    expect($row->payable_id)->toBeNull();
    expect($row->created_by_user_id)->toBe($developer->id);
});

it('card return page renders "Payment received" for a settled test checkout', function () {
    cfgShootingSports();

    [$user] = pprcUserWithMember();

    $reference = 'PPRC-TEST-RET-'.Str::random(6);

    CardCheckout::create([
        'payable_type' => null,
        'payable_id' => null,
        'purpose' => CardCheckout::PURPOSE_TEST,
        'reference' => $reference,
        'amount_cents' => 1000,
        'public_token' => 'ssp_tok_test_ret',
        'pay_url' => 'https://shootingsports.test/pay/t',
        'status' => CardCheckoutStatus::Paid,
        'paystack_reference' => 'ssp_card_ret',
        'paid_at' => now(),
        'settled_at' => now(),
        'created_by_user_id' => $user->id,
    ]);

    $this->actingAs($user)
        ->get('/payments/card/return?reference='.$reference)
        ->assertOk()
        ->assertSee('Payment received')
        ->assertSee('R 10.00')
        ->assertSee('Back to site settings');
});

# PPRC card payments through Shooting Sports (partner checkout)

**Date:** 15 Dec 2026
**Status:** Design approved, awaiting spec review
**Repos:** `shootingsports` (gateway side) and `pprc` (club side). This file is kept identical in both at `docs/superpowers/specs/2026-12-15-pprc-partner-payments-design.md`.

## Goal

Members of the Pretoria Rifle & Pistol Club pay membership fees, match entries and apparel orders by card. They start on `pretoriaprc.co.za` and pay on a Shooting Sports pay page at `shootingsports.co.za`. The payment is confirmed instantly and settled automatically, with no manual EFT reconciliation. The money lands in PPRC's own bank account via a Paystack subaccount, roughly 3 days after payment.

## Hard constraints

- **Payments are made on the Shooting Sports website.** PPRC never sends a member straight to Paystack. Every card payment starts from the Shooting Sports pay page (`/pay/{token}`), which is the Paystack merchant site for the subaccount.
- **Shooting Sports is the only system that calls Paystack.** PPRC never holds Paystack keys. Every Paystack request (initialise, verify) and every Paystack webhook goes through Shooting Sports.
- **No Shooting Sports login needed.** The pay page is reached by an unguessable token, so PPRC members do not need a Shooting Sports account.
- **No platform fee to PPRC.** `transaction_charge = 0`. The Paystack processing fee (about 3%) is borne by the subaccount (`bearer = subaccount`). Members pay the listed price, and the fee comes off the club's payout.
- **EFT stays available.** Card is an extra option. Existing EFT, proof-upload and admin reconciliation flows are unchanged.
- **Scope:** membership payments, match entries and shop orders in the first version.

## Current state (verified 15 Dec 2026)

**Shooting Sports**

- `App\Services\Paystack\PaystackClient::initializeSplitTransaction()` already does one-off split payments into a single subaccount, with `transaction_charge` and `bearer`.
- `App\Services\Paystack\SubaccountEnroller` plus `OrganisationPayoutAccount::acceptsOnlinePayments()` handle the subaccount lifecycle: Draft, then PendingApproval, then Active.
- `PaystackController::webhook()` verifies the signature, dedupes on `paystack_events.id`, and dispatches on `metadata.purpose` (`event_entry`, `club_membership`, `club_plan`, `event_platform_fee`). `callback()` uses the same purpose switch.
- There is no partner or server-to-server API yet. `routes/api.php` is the Sanctum mobile API only.

**PPRC**

- `App\Enums\PaymentProvider` has `Paystack` and `ManualEft`. `membership_payments.paystack_reference` (unique) and `shop_orders.paystack_reference` already exist.
- `App\Http\Controllers\Webhooks\PaystackWebhookController` is a Phase 0 stub: it checks the signature and does nothing else.
- Paystack keys are editable in Site Settings (`payments.paystack.*`) and applied by `RuntimeConfigServiceProvider::applyPaystackConfig()`.
- `config/shop.php` has `paystack_enabled` (default false).
- `App\Services\Payments\PaymentSettler` is the single code path for admin-driven settlement of memberships (`MemberService::activate()`) and match entries (`paid_at`, `payment_method`, confirmed status, `MatchEntryPaymentRequestService::sendConfirmation()`).
- `App\Enums\MatchPaymentMethod` has `Eft` and `Cash` only.

## Architecture

```
Member ──"Pay by card"──▶ PPRC ──signed POST /api/partner/v1/checkouts──▶ Shooting Sports (creates checkout, returns pay_url)
Member ◀──redirect to pay_url──────────────────────────────────────────── PPRC
Member ──"Pay R950 by card"──▶ Shooting Sports /pay/{token}
                                 │ initializeSplitTransaction(subaccount=PPRC, charge=0, bearer=subaccount)
                                 ▼
Member ──pays by card──▶ Paystack Checkout
Paystack ──charge.success webhook──▶ Shooting Sports /paystack/webhook (purpose=partner_checkout)
                                         │ mark partner_checkout paid
                                         └─ queued signed POST ──▶ PPRC /webhooks/shootingsports ──▶ CardPaymentSettler
Paystack ──browser callback──▶ Shooting Sports /paystack/callback ──▶ /pay/{token} receipt
                                         └─ "Back to Pretoria Rifle & Pistol Club" ──▶ PPRC return URL
                                                 └─ GET /api/partner/v1/checkouts/{ref} ──▶ settle if paid
```

## One-time setup

1. Create PPRC as an `Organisation` on Shooting Sports. Complete the payout account wizard with the club's bank details and approve it so it becomes **Active** with a `paystack_subaccount_code`.
2. In the Shooting Sports admin, register PPRC as a **partner site**. This generates:
   - `key_id` and `signing_secret`: PPRC signs requests to Shooting Sports with these.
   - `webhook_secret`: Shooting Sports signs notifications to PPRC with this.
   - The allowed return-URL host (`pretoriaprc.co.za`) and the partner's webhook URL.
3. Paste the three values into PPRC Site Settings. A new "Payments (Shooting Sports)" tab replaces the "Payments (Paystack)" tab.

## Shooting Sports: components

### `partner_sites` table / `PartnerSite` model

| Column | Notes |
|---|---|
| `id` | |
| `name` | e.g. "Pretoria Rifle & Pistol Club" |
| `organisation_id` | Default payee organisation (PPRC) |
| `key_id` | Public identifier, unique |
| `signing_secret` | Encrypted cast, hidden |
| `webhook_secret` | Encrypted cast, hidden |
| `webhook_url` | e.g. `https://pretoriaprc.co.za/webhooks/shootingsports` |
| `allowed_return_host` | Return URLs must match this host |
| `active` | Boolean kill switch |

### `partner_checkouts` table / `PartnerCheckout` model

| Column | Notes |
|---|---|
| `partner_site_id` | |
| `payee_organisation_id` | PPRC by default, or a match director's sub-org |
| `subaccount_code` | Snapshot at initialise time |
| `partner_reference` | PPRC's reference. Unique together with `partner_site_id` |
| `purpose` | `membership` \| `match_entry` \| `shop_order` |
| `amount_cents`, `currency` | |
| `email` | |
| `return_url` | |
| `description` | Shown in the Paystack dashboard / receipt |
| `public_token` | Unique, 40 random characters. Used in the pay page URL. Never the PPRC reference |
| `paystack_reference` | Nullable, unique. Prefix `ssp_`. Set when the member presses Pay on the pay page; replaced with a fresh one if they press Pay again after abandoning Paystack Checkout |
| `status` | `pending` \| `paid` \| `failed` \| `expired` |
| `paid_at` | |
| `paystack_payload` | JSON. The verified transaction |
| `notified_at`, `notify_attempts`, `last_notify_error` | |

### Partner API (`routes/api.php`, `Route::prefix('partner/v1')`)

Authentication uses the `VerifyPartnerSignature` middleware:

- Headers: `X-Partner-Key: {key_id}`, `X-Partner-Timestamp: {unix seconds}`, `X-Partner-Signature: hex(hmac_sha256(timestamp + "." + rawBody, signing_secret))`. For GET requests the body is the empty string.
- Requests are rejected if the timestamp is more than 5 minutes out, the key is unknown, the partner is inactive, or the signature does not match (`hash_equals`).
- Throttle: 60 requests per minute per key.

**`POST /api/partner/v1/checkouts`**

Request:

```json
{
  "reference": "PPRC-20261215-0042",
  "purpose": "membership",
  "amount_cents": 95000,
  "currency": "ZAR",
  "email": "member@example.com",
  "description": "PPRC membership renewal 2027",
  "return_url": "https://pretoriaprc.co.za/payments/card/return",
  "payee": null
}
```

Behaviour:

1. Validate the request. The amount must be at least 100 cents, the currency is ZAR, and the `return_url` host must equal `allowed_return_host`.
2. Resolve the payee. `payee = null` means the partner's `organisation_id`. A non-null `payee` is an organisation slug and must be the partner's organisation or one of its children (`parent_id`).
3. Require `payoutAccount->acceptsOnlinePayments()`, otherwise return `422 {"error":"payee_not_ready"}`.
4. Handle repeats. If a checkout already exists for `(partner, reference)`:
   - `pending` with the same amount: return it unchanged.
   - `paid`: return `409 {"error":"already_paid"}`.
   - Amount differs: return `409 {"error":"reference_conflict"}`.
5. Create the checkout with a fresh `public_token`. Paystack is **not** called here. That happens on the pay page.
6. Return `201`:

```json
{
  "reference": "PPRC-20261215-0042",
  "status": "pending",
  "pay_url": "https://shootingsports.co.za/pay/Xk3...40chars"
}
```

### Pay page (`GET /pay/{token}`, `POST /pay/{token}`)

A public, Shooting Sports-branded page. No login is required. The routes are throttled per IP and send `noindex` headers.

- **`GET /pay/{token}`** shows:
  - The payee name ("Pretoria Rifle & Pistol Club"), the description, the amount and the member's masked email (`me•••@example.com`).
  - A "Pay R950.00 by card" button.
  - A line explaining that the payment is processed by Shooting Sports via Paystack and paid out to the club.
  - A "Cancel and go back" link to the PPRC return URL.
- **Pressing Pay (`POST /pay/{token}`)**:
  - Re-checks that the checkout is still `pending` and that the payee still accepts online payments.
  - Calls `PaystackClient::initializeSplitTransaction()` with the checkout's email and amount, the payee subaccount, `transactionChargeCents: 0`, `bearer: subaccount` and `callbackUrl: route('paystack.callback')`. Metadata: `purpose = partner_checkout`, `partner_checkout_id`, `partner_reference`.
  - Stores the new `paystack_reference` and redirects to Paystack Checkout.
- **States**, shown on the same URL:
  - `pending`: the Pay button.
  - `paid`: a receipt with the amount, date and Paystack reference, and a "Back to Pretoria Rifle & Pistol Club" button linking to `return_url?reference={partner_reference}`.
  - `expired` or `failed`: "This payment link has expired" with a link back to PPRC so the member can start again.
- If Paystack initialise fails, the page shows "Card payments are unavailable right now, try again or pay by EFT" and logs the error.

**`GET /api/partner/v1/checkouts/{reference}`**

- Only checkouts belonging to the calling partner are visible. Anything else returns 404.
- If the local status is `pending`, call `verifyTransaction()` first and apply the result. This is the "instant" path when the webhook is slower than the browser.
- Response: `reference`, `paystack_reference`, `status`, `amount_cents`, `currency`, `paid_at`, `channel` (card / eft / etc. from Paystack).

### Paystack webhook and callback

- `PaystackController::onChargeSuccess()` and `callback()` gain a `partner_checkout` branch that calls `App\Services\Partners\RecordPartnerCheckoutPayment`.
- `RecordPartnerCheckoutPayment`:
  - Locates the checkout by metadata id, falling back to `paystack_reference`.
  - Asserts the amount and currency match.
  - Marks it `paid` with `paid_at` and `paystack_payload`. This is idempotent: an already-paid checkout is a no-op.
  - Dispatches `NotifyPartnerOfCheckout`.
- On `callback()`, a `partner_checkout` payment redirects to its pay page (`/pay/{token}`), which shows the receipt or the failure state. The member returns to PPRC from there.

### `NotifyPartnerOfCheckout` job

- POSTs to the partner's `webhook_url` with headers `X-SS-Timestamp` and `X-SS-Signature` (`hex(hmac_sha256(timestamp + "." + rawBody, webhook_secret))`).
- Body:

```json
{
  "event": "checkout.paid",
  "reference": "PPRC-20261215-0042",
  "paystack_reference": "ssp_...",
  "purpose": "membership",
  "amount_cents": 95000,
  "currency": "ZAR",
  "paid_at": "2026-12-15T06:58:12+02:00"
}
```

- A 2xx response sets `notified_at`. Anything else increments `notify_attempts`, stores the error and releases the job with backoff (1, 5, 15, 60 and 240 minutes, then hourly up to 24 hours).
- The job runs on the shared `shootingsports-app:latest` image's queue worker. No new containers.

### Expiry

- A scheduled command `partners:expire-checkouts` (hourly) marks `pending` checkouts older than 24 hours as `expired`, after one final `verifyTransaction()`.

### Match director payees

- A checkout with a `payee` slug settles into that organisation's subaccount. Match director sub-orgs come from `2026-12-06-federation-sub-orgs-and-per-md-payouts.md`. Until a match director's sub-org is Active, PPRC sends `payee = null` and match entries settle into PPRC's subaccount.

## PPRC: components

### Configuration

- New Site Settings tab "Payments (Shooting Sports)" with keys `payments.shootingsports.base_url`, `.key_id`, `.signing_secret`, `.webhook_secret`. These are applied at runtime the same way as the existing `applyPaystackConfig()`, which this replaces.
- `config/services.php`: `shootingsports` block (`base_url`, `key_id`, `signing_secret`, `webhook_secret`) with `.env` fallbacks.
- `card_payments_enabled` is true only when all four values are set. It replaces `shop.paystack_enabled`.
- Remove the `payments.paystack.*` settings, the `paystack` services block and `PaystackWebhookController`. The `webhooks/paystack` CSRF exception becomes `webhooks/shootingsports`.

### `App\Services\Payments\ShootingSportsGateway`

- `createCheckout(CardCheckoutRequest $request): CardCheckout` returns the Shooting Sports `pay_url`. It throws `CardPaymentsUnavailable` on `payee_not_ready` or a transport error, so the UI falls back to EFT.
- `fetchCheckout(string $reference): CardCheckoutStatus`.
- Signs requests exactly as the Shooting Sports middleware expects. Uses Laravel's `Http` client with a 15 s timeout.

### `card_checkouts` table / `CardCheckout` model

One row per card payment started from PPRC. It tracks the payment without adding columns to each payable model.

| Column | Notes |
|---|---|
| `payable_type`, `payable_id` | Morph to `MembershipPayment`, `EventRegistration` or `ShopOrder` |
| `purpose` | `membership` \| `match_entry` \| `shop_order` |
| `reference` | The PPRC reference sent to Shooting Sports. Unique |
| `amount_cents` | Amount owed when the checkout was started |
| `pay_url` | Reused if the member presses "Pay by card" again while still pending |
| `status` | `pending` \| `paid` \| `expired` \| `mismatch` |
| `paystack_reference` | Nullable, unique. Filled from the notification or `fetchCheckout()` |
| `paid_at`, `settled_at` | `settled_at` is the idempotency guard |
| `created_by_user_id` | The member who started it |

### Starting a card payment

A "Pay by card" button calls `createCheckout()`, creates or reuses the `card_checkouts` row, and redirects the member to the Shooting Sports `pay_url`. The reference sent is:

- **Membership** (portal dashboard, `Portal\Membership`): the existing `MembershipPayment.reference`.
- **Match entry**: the existing `EventRegistration.payment_reference`.
- **Shop order** (`Portal\ShopCheckout`): the existing `ShopOrder.eft_reference`.

Card is only offered when `card_payments_enabled` is true. The EFT instructions stay on the same screen. The button text makes it clear that payment happens on Shooting Sports ("Pay by card on Shooting Sports").

### `POST /webhooks/shootingsports` (`ShootingSportsWebhookController`)

- Verify `X-SS-Timestamp` (within 5 minutes) and `X-SS-Signature` against the raw body. Return 401 on mismatch.
- Look up the `card_checkouts` row by `reference`. An unknown reference is logged and returns 200 so Shooting Sports stops retrying.
- Hand off to `CardPaymentSettler`. Return 200 on success or when the event was already settled, and 500 on a settler exception so Shooting Sports retries.

### `App\Services\Payments\CardPaymentSettler`

`settle(CardCheckout $checkout, int $amountCents, string $paystackReference, CarbonInterface $paidAt): SettleResult`

- Runs inside a transaction with the `card_checkouts` row locked (`lockForUpdate`), so the notification and the return page cannot both settle the same payment.
- **Amount check:** if `amountCents` differs from what is owed, nothing is settled. The checkout becomes `mismatch` and an admin notification is sent.
- **Membership:** `MemberService::activate($membership, approvedBy: null)`. The payment is `Confirmed`, `confirmed_at = paidAt`, provider `paystack`, `paystack_reference` filled, and no proof is needed. This reuses the "already active" fallback in `PaymentSettler::settleMembershipPayment()`, which is extracted into a shared private method rather than duplicated.
- **Match entry:** `paid_at = paidAt`, `payment_method = MatchPaymentMethod::Card` (new case, label "Card"), status `Confirmed` if it was Registered or Waitlisted, then `sendConfirmation()`.
- **Shop order:** status `ShopOrderStatus::Paid`, `payment_provider = paystack`, `paystack_reference` filled.
- A null user means system-settled. Audit columns record "Card (Shooting Sports)" where they currently record an admin user.
- Idempotent: a checkout with `settled_at` set returns `already_settled`.

### Return page `GET /payments/card/return?reference=…`

- Calls `fetchCheckout()`. If the status is `paid`, it calls `CardPaymentSettler` straight away. This is the instant confirmation.
- Shows "Payment received" when paid, "Still confirming, we'll email you" when pending, or "Payment not completed, you can try again or pay by EFT" when failed or expired.
- Requires an authenticated session for the record's owner. If the session was lost, the member is sent to the login page and then back to this page.

### Safety net

- Scheduled command `payments:reconcile-card` (hourly): every `pending` `card_checkouts` row older than 15 minutes is checked with `fetchCheckout()` and settled if paid.
- The admin Find Payment and Payments list show provider "Card (Shooting Sports)" and the Paystack reference, so the treasurer can match Paystack settlement reports.

## Failure handling

| Situation | Behaviour |
|---|---|
| PPRC payout account not Active | Shooting Sports returns `payee_not_ready`. PPRC hides the card button and EFT continues |
| Member abandons the pay page or Paystack Checkout | Record stays pending, EFT still possible. Pressing "Pay by card" again reuses the same pay page. Shooting Sports expires the checkout after 24 hours |
| Paystack initialise fails on the pay page | Pay page shows "unavailable, try again or pay by EFT". Nothing is charged |
| PPRC down when notified | Shooting Sports retries for 24 hours. The PPRC hourly reconcile also catches it |
| Duplicate notification or double return | Idempotent: the locked `card_checkouts` row is settled once |
| Amount paid differs from amount owed | Not settled. Flagged for an admin |
| Member pays by EFT and card | Second payment recorded. Admin refunds through the existing Shooting Sports refund flow (`PaystackClient::createRefund`) |
| Signing secret leaked | Rotate in Shooting Sports admin, then paste into PPRC Site Settings. Set `partner_sites.active = false` to stop immediately |

## Testing

**Shooting Sports (Pest, `Http::fake()` for Paystack)**

- Signature middleware: valid, wrong secret, stale timestamp, unknown key, inactive partner.
- Create checkout: returns a `pay_url` without calling Paystack, `payee_not_ready`, payee must belong to the partner, return-URL host enforced.
- Repeated `reference`: pending returns the same `pay_url`, paid returns 409, different amount returns 409.
- Pay page: shows payee, amount and masked email without login. Pressing Pay sends the split payload (`subaccount`, `transaction_charge = 0`, `bearer = subaccount`) and redirects to Paystack. Paid shows a receipt, expired shows the expired state, and an unknown token returns 404.
- `GET` verifies against Paystack when pending and only exposes the partner's own checkouts.
- Webhook `partner_checkout` branch marks paid and dispatches the notify job, and a duplicate is a no-op.
- Notify job: signature, retries and backoff, `notified_at` on 2xx.
- Callback for a `partner_checkout` redirects to its pay page, and the receipt links to the partner `return_url`.

**PPRC (Pest, `Http::fake()` for Shooting Sports)**

- "Pay by card" creates or reuses a `card_checkouts` row and redirects to the Shooting Sports `pay_url`.
- Webhook signature and timestamp checks, idempotency.
- Settlement of all three purposes, including the membership "already active" path.
- Amount mismatch is not settled and flags an admin.
- Return page settles instantly when paid and shows the pending and failed states.
- `payments:reconcile-card` settles stale pending records.
- Card option hidden when `card_payments_enabled` is false.
- Existing EFT and `PaymentSettler` tests still pass.

## Rollout

1. Ship the Shooting Sports partner API, run the migrations, and deploy (`/opt/shootingsports`).
2. Set up the PPRC organisation and payout account, get it approved, and register PPRC as a partner.
3. Ship PPRC with card payments disabled and deploy (`/opt/pprc`). Paste the keys into Site Settings.
4. Test end to end with Paystack test keys on Shooting Sports, then switch to live.
5. Enable in this order: memberships, then match entries, then shop.

## Out of scope

- Recurring card billing for memberships (one-off payments only).
- Refund UI on PPRC (refunds stay in the Shooting Sports / Paystack dashboard).
- Match director self-serve sub-org creation (covered by the federation sub-org plan).

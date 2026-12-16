# Shooting Sports — Partner Card Payments: Build Spec for the SS Dev

> **⚠️ Superseded on 2026-12-16.** The live contract now lives in
> [`docs/partner-integration.md`](../partner-integration.md). Field names
> and signature recipe below are frozen at the pre-convergence shape
> (`partner_reference`, `amount`, `customer_email`, `\n` separator). Kept
> only for historical context on how the first deploy was designed. Do
> **not** build against this doc — see the live contract instead.
>
> Audience: the developer building the **Shooting Sports** side.
> Companion: [`docs/superpowers/specs/2026-12-15-pprc-partner-payments-design.md`](../superpowers/specs/2026-12-15-pprc-partner-payments-design.md) (full design rationale).
> The PPRC side is **done and deployed** — this doc is the contract you need to match.

---

## 1. The 30-second overview

A PPRC member clicks **Pay by card** on pretoriaprc.co.za. PPRC bounces them to a
Shooting Sports pay page, where they enter their card on **your** Paystack
integration (configured with PPRC's subaccount). When the payment settles,
you send a signed webhook back to PPRC and PPRC flips the membership /
match entry / shop order to Paid.

Money lands in **PPRC's** bank account (via the Paystack subaccount),
not Shooting Sports'. SS is the Paystack **merchant of record**; PPRC is a
subaccount under that merchant.

```
┌─────────┐  1. POST /api/partner/v1/checkouts        ┌──────────────────┐
│  PPRC   │ ──────────────────────────────────────▶   │ Shooting Sports  │
│ portal  │  2. redirect member to pay_url            │  (you build)     │
│         │ ◀─────────────────────────────────────    │                  │
└─────────┘  3. member pays via Paystack              └──────────────────┘
      ▲                                                       │
      │                                                       │ 4. Paystack webhook
      │ 5. POST /webhooks/shootingsports (signed)             │    settles the txn
      └───────────────────────────────────────────────────────┘
      6. member bounces back to /payments/card/return?reference=...
         (PPRC also does a status GET here as a safety net)
```

---

## 2. Getting PPRC talking to you (setup, before any code)

Create a `partner_sites` row for PPRC with:

| Field | Value |
|---|---|
| `name` | Pretoria Precision Rifle Club |
| `slug` | `pprc` |
| `base_url` | `https://pretoriaprc.co.za` |
| `webhook_url` | `https://pretoriaprc.co.za/webhooks/shootingsports` |
| `paystack_subaccount_code` | the SUBxxx code PPRC gives you from their Paystack dashboard |
| `key_id` | generated, e.g. `ssp_live_abc123...` — public identifier, shown in PPRC admin |
| `signing_secret` | generated, 32+ random bytes, hex or base64 — **shown once** |
| `webhook_secret` | generated, 32+ random bytes — **shown once** |
| `active` | true |

Hand PPRC the three secrets. They paste them into **Admin → Site settings →
Payments (Shooting Sports)**. That saves them encrypted in PPRC's
`site_settings` table and the "Pay by card" buttons turn on across the portal.

---

## 3. Three HTTP surfaces you must build

### 3a. `POST /api/partner/v1/checkouts` — start a checkout

PPRC calls this to obtain a pay URL.

**Request headers:**
```
X-Partner-Key: ssp_live_abc123...
X-Partner-Timestamp: 1734259200
X-Partner-Signature: f4c2...   (hex sha256-HMAC, see §4)
Content-Type: application/json
```

**Request body** (field-for-field — PPRC's DTO is [`CardCheckoutRequest`](../../app/Services/Payments/ShootingSports/CardCheckoutRequest.php)):
```json
{
  "reference": "PPRC-MEM-20261215-0001",
  "purpose": "membership",
  "amount_cents": 95000,
  "currency": "ZAR",
  "email": "member@example.com",
  "description": "Standard Membership · PPRC-MEM-20261215-0001",
  "return_url": "https://pretoriaprc.co.za/payments/card/return?reference=PPRC-MEM-20261215-0001"
}
```

- `reference` — unique per payment on PPRC's side. Treat as the correlation ID.
  Store it on your `checkouts` row and send it back verbatim in every response
  and the webhook.
- `purpose` ∈ `{"membership", "match_entry", "shop_order"}`. Metadata only — you
  don't need branching logic, just stash it for display in the SS admin.
- `amount_cents` — ZAR cents. Pass straight to Paystack as `amount`.
- `return_url` — redirect the member back here once they've paid (success OR
  cancel). PPRC will poll your `GET /checkouts/{reference}` as a safety net.

**Success response (201):**
```json
{
  "reference": "PPRC-MEM-20261215-0001",
  "status": "pending",
  "pay_url": "https://shootingsports.co.za/pay/<opaque-token>"
}
```
PPRC saves `pay_url` on its `card_checkouts` row and redirects the member to it.

**Error responses PPRC already handles gracefully:**

| HTTP | Body | PPRC behaviour |
|---|---|---|
| 401 | `{"error":"bad_signature"}` | 500s internally (shouldn't happen in prod) |
| 422 | `{"error":"payee_not_ready"}` | member sees "Card payments are unavailable", EFT fallback |
| 409 | `{"error":"already_paid","paystack_reference":"...","amount_cents":...,"paid_at":"..."}` | PPRC settles locally from the included payload, no new checkout created |
| 409 | `{"error":"reference_conflict"}` | member sees "something went wrong, try again" |
| 5xx | anything | PPRC catches `CardPaymentsUnavailable::transport()` and falls back |

Return `already_paid` when a `reference` appears twice — e.g. the member clicked
twice, you already have a settled checkout for it, don't create a second
Paystack txn.

### 3b. `GET /api/partner/v1/checkouts/{reference}` — fetch status

PPRC calls this on the return page (instant-settle if the webhook hasn't landed
yet) and from the hourly `payments:reconcile-card` command. Same signing scheme
as §3a but body is empty — sign `"{timestamp}."` for the body-component.

**Response (200):**
```json
{
  "reference": "PPRC-MEM-20261215-0001",
  "paystack_reference": "ssp_abc_xyz_123",   // null until paid
  "status": "paid",                          // "pending" | "paid" | "expired"
  "amount_cents": 95000,
  "currency": "ZAR",
  "paid_at": "2026-12-15T10:11:22Z",         // null unless paid
  "channel": "card"                          // informational
}
```

404 if the reference is unknown (PPRC logs + continues).

### 3c. `POST https://pretoriaprc.co.za/webhooks/shootingsports` — tell PPRC it's settled

Fire this immediately when your Paystack webhook / verify-transaction call
confirms the charge.

**Headers you must send:**
```
X-SS-Timestamp: 1734259300
X-SS-Signature: 3d7e...   (hex sha256-HMAC, see §4, using webhook_secret)
Content-Type: application/json
```

**Body:**
```json
{
  "event": "checkout.paid",
  "reference": "PPRC-MEM-20261215-0001",
  "paystack_reference": "ssp_abc_xyz_123",
  "amount_cents": 95000,
  "currency": "ZAR",
  "paid_at": "2026-12-15T10:11:22Z"
}
```

**Retry policy:** PPRC returns `200` on both first-settle and already-settled,
so you can retry freely. Timestamp window is **±300 seconds**; older signed
requests are rejected (`401`). Resign on each retry.

**Response you'll see from PPRC:**

| PPRC HTTP | Meaning on your end |
|---|---|
| `200` | Settled or already settled — stop retrying |
| `200` + warn log | Unknown reference — stop retrying (nothing PPRC can do) |
| `401` | Bad signature or stale timestamp — fix and resend |
| `500` | PPRC blew up — retry with backoff |

---

## 4. HMAC signing (one scheme, used three places)

**The canonical string is `"{timestamp}.{raw_body}"`.** `raw_body` is the
JSON string **exactly as sent over the wire** (byte-for-byte). Sign it before
you serialize-then-reserialize; don't trust a middleware that reparses.

```
signature = hex(hmac_sha256(secret, timestamp + "." + raw_body))
```

### 4a. Signing an outbound request (PHP, matches PPRC's gateway)

```php
$timestamp = time();
$rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
$signature = hash_hmac('sha256', $timestamp . '.' . $rawBody, $signingSecret);

Http::withHeaders([
    'X-Partner-Key'       => $keyId,
    'X-Partner-Timestamp' => (string) $timestamp,
    'X-Partner-Signature' => $signature,
])->withBody($rawBody, 'application/json')->post($url);
```

### 4b. Signing an outbound request (Node)

```js
import crypto from "node:crypto";

const timestamp = Math.floor(Date.now() / 1000);
const rawBody = JSON.stringify(payload);
const signature = crypto
  .createHmac("sha256", webhookSecret)
  .update(`${timestamp}.${rawBody}`)
  .digest("hex");

await fetch(url, {
  method: "POST",
  headers: {
    "X-SS-Timestamp": String(timestamp),
    "X-SS-Signature": signature,
    "Content-Type": "application/json",
  },
  body: rawBody,
});
```

### 4c. Verifying an inbound request

Reject unless **all three** are true:
1. `abs(now - timestamp) <= 300`
2. `hash_equals(expected, provided)` — use timing-safe compare (`hash_equals`
   in PHP, `crypto.timingSafeEqual` in Node)
3. The `key_id` (partner-request only) maps to an active `partner_sites` row

### 4d. Test vector you can hardcode in your tests

With:
- `signing_secret = "test-secret"`
- `timestamp = 1700000000`
- `raw_body = '{"reference":"T-1","amount_cents":100}'`

Signature should be:
```
78c4e6d6c10e4c85c6f78f52d4b44b1c2a6a5dd55be3b4ad0a3f8fa94e7e8e05
```
(If your implementation produces something else, you're probably stringifying the
JSON with different whitespace. Sign the exact bytes, don't re-serialize.)

---

## 5. Paystack integration (the money-flow bit)

When you create the Paystack transaction inside §3a:

```json
POST https://api.paystack.co/transaction/initialize
Authorization: Bearer <YOUR Paystack secret key>

{
  "email": "<from the request>",
  "amount": <amount_cents from the request>,
  "currency": "ZAR",
  "reference": "ssp_pprc_<your-internal-id>",
  "callback_url": "https://shootingsports.co.za/pay/<token>/complete",
  "subaccount": "<PPRC's subaccount code from partner_sites>",
  "bearer": "subaccount",
  "metadata": {
    "partner_slug": "pprc",
    "partner_reference": "<reference from the request>",
    "purpose": "<purpose from the request>"
  }
}
```

Key choices:
- `subaccount` + `bearer=subaccount` → PPRC gets the money, PPRC pays the
  Paystack fee. SS stays out of the money flow entirely.
- `reference` on the Paystack side is **yours**, not PPRC's. Keep PPRC's
  `reference` in `metadata.partner_reference` so you can round-trip it back
  through the webhook.
- Don't set `transaction_charge` for pure pass-through. If SS wants a
  platform fee later, set it in cents here — it comes off the subaccount's
  settlement.

Your own Paystack webhook (`charge.success`) is where you fire §3c. Verify the
Paystack signature there, pull the `reference`, load your checkout row, then
call the PPRC webhook.

---

## 6. Database sketch (SS side)

Minimum tables to make the contract work. Field types are MySQL-ish — adapt
freely.

```sql
CREATE TABLE partner_sites (
    id                       BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    slug                     VARCHAR(40)  NOT NULL UNIQUE,
    name                     VARCHAR(120) NOT NULL,
    base_url                 VARCHAR(255) NOT NULL,
    webhook_url              VARCHAR(255) NOT NULL,
    paystack_subaccount_code VARCHAR(40)  NOT NULL,
    key_id                   VARCHAR(80)  NOT NULL UNIQUE,
    signing_secret           TEXT         NOT NULL,     -- encrypted at rest
    webhook_secret           TEXT         NOT NULL,     -- encrypted at rest
    active                   BOOLEAN      NOT NULL DEFAULT TRUE,
    created_at               TIMESTAMP    NULL,
    updated_at               TIMESTAMP    NULL
);

CREATE TABLE partner_checkouts (
    id                      BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    partner_site_id         BIGINT UNSIGNED NOT NULL,
    partner_reference       VARCHAR(80)  NOT NULL,     -- PPRC's reference
    paystack_reference      VARCHAR(80)  NULL UNIQUE,  -- your Paystack ref
    purpose                 VARCHAR(20)  NOT NULL,
    amount_cents            INT UNSIGNED NOT NULL,
    currency                CHAR(3)      NOT NULL DEFAULT 'ZAR',
    email                   VARCHAR(255) NOT NULL,
    description             VARCHAR(255) NULL,
    return_url              VARCHAR(500) NOT NULL,
    pay_url                 VARCHAR(500) NULL,
    status                  VARCHAR(20)  NOT NULL DEFAULT 'pending',  -- pending|paid|expired
    paid_at                 TIMESTAMP    NULL,
    webhook_sent_at         TIMESTAMP    NULL,
    webhook_delivery_status VARCHAR(20)  NULL,          -- 'ok' | 'failed' | 'retry'
    created_at              TIMESTAMP    NULL,
    updated_at              TIMESTAMP    NULL,
    UNIQUE (partner_site_id, partner_reference),
    INDEX   (status, created_at)
);

CREATE TABLE partner_webhook_attempts (
    id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    partner_checkout_id BIGINT UNSIGNED NOT NULL,
    attempted_at       TIMESTAMP NOT NULL,
    response_status    SMALLINT UNSIGNED NULL,
    response_body      TEXT NULL,
    error              TEXT NULL
);
```

`partner_sites.signing_secret` and `webhook_secret` should sit under
application-level encryption (Laravel `Crypt::encryptString` or equivalent).
Never log them in plaintext.

---

## 7. Checkout expiry

Pending checkouts older than 24 hours should flip to `status='expired'`
(cron job, hourly). PPRC's reconcile command fetches `GET /checkouts/{ref}`
and treats `expired` as "give up on this one, let the member click Pay by
card again to start fresh".

---

## 8. Go-live checklist

- [ ] `partner_sites` row created for PPRC with all four Paystack / crypto
      fields populated
- [ ] Three endpoints (§3a, §3b, §3c) return the exact JSON shapes above
- [ ] HMAC signing passes the test vector in §4d
- [ ] Timestamp window enforced (±300s) on both inbound and outbound
- [ ] `charge.success` Paystack webhook triggers §3c
- [ ] Idempotent: calling §3a twice with the same `reference` returns the same
      `pay_url` (reuse the row, don't create a second Paystack txn)
- [ ] `reference_conflict` returned when a `reference` is reused with
      different `amount_cents` / `email`
- [ ] Expiry job promotes 24h+ pending checkouts to `expired`
- [ ] PPRC's `tests/Feature/PartnerCardPaymentsTest.php` can be run against
      your staging env with env vars swapped — if it passes end-to-end, you're
      done

---

## 9. What to send PPRC on handover

```
SHOOTINGSPORTS_BASE_URL=https://shootingsports.co.za   # or staging URL
SHOOTINGSPORTS_KEY_ID=ssp_live_...
SHOOTINGSPORTS_SIGNING_SECRET=...   # 32+ bytes
SHOOTINGSPORTS_WEBHOOK_SECRET=...   # 32+ bytes
```

PPRC either pastes these into **Admin → Site settings → Payments (Shooting
Sports)** or sets them as env vars on the server and restarts the queue +
scheduler containers.

---

## 10. Useful reading on the PPRC side

- Full design + why decisions: [`docs/superpowers/specs/2026-12-15-pprc-partner-payments-design.md`](../superpowers/specs/2026-12-15-pprc-partner-payments-design.md)
- Live contract DTOs (field names must match these):
  - [`app/Services/Payments/ShootingSports/CardCheckoutRequest.php`](../../app/Services/Payments/ShootingSports/CardCheckoutRequest.php)
  - [`app/Services/Payments/ShootingSports/CardCheckoutResponse.php`](../../app/Services/Payments/ShootingSports/CardCheckoutResponse.php)
  - [`app/Services/Payments/ShootingSports/CardCheckoutStatus.php`](../../app/Services/Payments/ShootingSports/CardCheckoutStatus.php)
- How PPRC signs outbound: [`app/Services/Payments/ShootingSports/ShootingSportsGateway.php`](../../app/Services/Payments/ShootingSports/ShootingSportsGateway.php)
- How PPRC verifies your webhook: [`app/Http/Controllers/Webhooks/ShootingSportsWebhookController.php`](../../app/Http/Controllers/Webhooks/ShootingSportsWebhookController.php)
- Test suite that doubles as a contract spec: [`tests/Feature/PartnerCardPaymentsTest.php`](../../tests/Feature/PartnerCardPaymentsTest.php) — if you can make these pass against your staging box with a proxy, you've shipped it.

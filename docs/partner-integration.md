# Shooting Sports — PPRC Partner Integration

> **Mirror of the authoritative contract.** The matching document on the
> Shooting Sports repo is `docs/partner-integration.md`. If the two ever
> disagree, the SS repo wins — open an issue on both sides.
>
> **Last converged:** 2026-12-16 (PPRC commits `133724c`..`464ef66`,
> SS side verified via live probe → `HTTP 404` on signature + body).

PPRC takes card payments through Shooting Sports. Members click **Pay by
card**, PPRC creates a checkout on SS, the member pays on SS's page via
PPRC's Paystack subaccount, and SS sends PPRC a signed webhook when the
charge settles. Money lands in PPRC's bank account; SS is the Paystack
merchant of record.

```
PPRC ──POST /api/partner/v1/checkouts──▶ SS            (signed, signing_secret)
PPRC ◀────── 201 {public_token, pay_url, expires_at} ── SS
   browser redirect to pay_url
                       member pays on SS
PPRC ◀──POST /webhooks/shootingsports── SS             (signed, webhook_secret)
PPRC ──POST  204 ─────────────────────▶ SS
PPRC ──GET  /api/partner/v1/checkouts/{reference}──▶ SS  (safety-net poll)
PPRC ◀──200 {status, paystack_reference, paid_at, …} ── SS
```

---

## 1. Signatures and headers

**One recipe, both directions:**

```
X-Partner-Timestamp: <unix seconds, must be within ±300s of SS clock>
X-Partner-Signature: hex(hmac_sha256($timestamp . "." . $rawBody, $secret))
X-Partner-Key:       <PPRC's key_id>
```

The separator is a **literal `.`** (dot). It is not `\n`, `|`, `:`, or
anything else. For a GET request the body is `""`, so the signature covers
`"$timestamp."` alone.

**Two secrets, one per direction:**

| Direction           | Secret           | PPRC storage                               |
| ------------------- | ---------------- | ------------------------------------------ |
| PPRC → SS (API)     | `signing_secret` | `settings[payments.shootingsports.signing_secret]` |
| SS → PPRC (webhook) | `webhook_secret` | `settings[payments.shootingsports.webhook_secret]` |

Both are shown **once** on the SS admin when the partner site is created.
The partner-key (`key_id`) is public — only the two secrets are sensitive.

**Clock skew:** ±300 seconds. Both sides reject a timestamp outside the
window with HTTP 401.

---

## 2. `POST /api/partner/v1/checkouts` — create a checkout

PPRC → SS. Starts a card checkout and returns a hosted pay URL.

### Request body

```json
{
  "reference":               "PPRC-MEM-250115-7f3a",
  "purpose":                 "membership",
  "amount_cents":            95000,
  "currency":                "ZAR",
  "email":                   "shooter@example.co.za",
  "customer_name":           "Jordan Example",
  "description":             "PPRC annual membership · PPRC-MEM-250115-7f3a",
  "return_url":              "https://pretoriaprc.co.za/payments/card/return?reference=PPRC-MEM-250115-7f3a",
  "payee_organisation_slug": "pprc"
}
```

| Field                     | Type   | Required | Notes |
| ------------------------- | ------ | -------- | ----- |
| `reference`               | string | yes | PPRC's unique reference (unique across all PPRC checkouts for all time). |
| `purpose`                 | enum   | yes | One of `membership`, `match_entry`, `shop_order`. Local `test` is sent as `membership`. |
| `amount_cents`            | int    | yes | Integer cents. Must be ≥ 100 (R1). |
| `currency`                | string | no  | Defaults to `ZAR` on SS side. |
| `email`                   | string | yes | For the Paystack receipt. |
| `customer_name`           | string | yes | Sourced from the member / shooter / shop-order being billed. Never the email. |
| `description`             | string | optional | Shown on the pay page + Paystack narration. |
| `return_url`              | string | required | Where "Back to PPRC" on the receipt sends the browser. |
| `payee_organisation_slug` | string | yes | Which sub-org / Paystack subaccount to settle into. PPRC always sends `pprc`. |

### Response — 201 Created

```json
{
  "public_token": "ssp_tok_01HPG…",
  "status":       "pending",
  "pay_url":      "https://shootingsports.co.za/pay/ssp_tok_01HPG…",
  "expires_at":   "2026-01-16T09:12:04+02:00"
}
```

PPRC persists all four on the `card_checkouts` row. `public_token` is
stored for webhook cross-check and audit; it is **not** used in URLs.

### Errors

| HTTP | Body                                      | PPRC behaviour |
| ---- | ----------------------------------------- | -------------- |
| 401  | `{"error":"bad_signature"}`               | Admin notice "credentials or signature wrong"; no retry. |
| 409  | `{"error":"already_paid"}`                | `CardPaymentsUnavailable::alreadyPaid` — UI says "already paid, refresh". |
| 409  | `{"error":"reference_conflict"}`          | `CardPaymentsUnavailable::referenceConflict` — amount changed since the pending row was created. |
| 422  | `{"error":"payee_not_ready"}`             | `CardPaymentsUnavailable::payeeNotReady` — PPRC's Paystack subaccount isn't live yet on SS. |
| 422  | Laravel validator body with `errors: {…}` | Transport error; details go into `laravel.log` under `ShootingSports createCheckout failed`. |
| 5xx  | any                                       | Retried three times at 200ms by the gateway; then transport error. |

---

## 3. `GET /api/partner/v1/checkouts/{reference}` — status check

PPRC → SS. Called by:

- `CardReturnController` on the return page, in case the webhook hasn't
  arrived yet when the member clicks "Back to PPRC".
- `payments:reconcile-card` hourly for pending rows older than 15 minutes.

**Path:** `/api/partner/v1/checkouts/{reference}`. No query string. The
reference is `rawurlencode`'d because PPRC references are URL-safe anyway,
but the client encodes defensively.

### Response — 200 OK

```json
{
  "reference":          "PPRC-MEM-250115-7f3a",
  "status":             "paid",
  "amount_cents":       95000,
  "currency":           "ZAR",
  "paystack_reference": "ssp_card_01HPG…",
  "paid_at":            "2026-01-15T14:08:22+02:00",
  "expires_at":         null,
  "channel":            "card"
}
```

| Field                | Required | Notes |
| -------------------- | -------- | ----- |
| `reference`          | yes      | Echoes the path parameter. |
| `status`             | yes      | One of `pending`, `paid`, `failed`, `expired`. |
| `amount_cents`       | yes      | Snapshot of the checkout amount. PPRC compares this with the row's `amount_cents`; a mismatch halts settlement and flags for an admin. |
| `currency`           | yes      | `ZAR`. |
| `paystack_reference` | only when paid | SS's Paystack transaction reference. |
| `paid_at`            | only when paid | ISO-8601. |
| `expires_at`         | only when pending | ISO-8601. Reconcile command uses this to decide between "keep polling" and "flip the local row to expired". |
| `channel`            | optional | `card`, `bank`, `ussd`, … purely informational. |

### Errors

| HTTP | PPRC behaviour |
| ---- | -------------- |
| 404  | Returns `null`; PPRC treats it as "SS has no record" and leaves the local row alone. |
| 5xx  | Retried; transport error if retries exhausted. |

**Silent-drop risk:** if SS renames any of these response keys without
telling PPRC, PPRC will silently default (e.g. `amount_cents → 0`) and
`CardPaymentSettler` will flag a mismatch. The PPRC-side regression test
`fetches a checkout by partner reference in the path with no query
string` is the alarm bell.

---

## 4. `POST /webhooks/shootingsports` — SS pushes updates

SS → PPRC. Mounted at `https://pretoriaprc.co.za/webhooks/shootingsports`.
No CSRF, no session, no auth middleware — the signature headers are the
authentication.

### Event types

| Event                     | Body fields                                                                                      | Semantics |
| ------------------------- | ------------------------------------------------------------------------------------------------ | --------- |
| `partner_checkout.paid`   | `reference`, `public_token`, `amount_cents`, `paystack_reference`, `paid_at`                     | Card settled. PPRC activates the payable. |
| `partner_checkout.failed` | `reference`, `public_token`, `reason?`                                                           | Card declined. PPRC flags the row `failed`, leaves the payable in `pending` so the member can retry. |
| `partner_checkout.expired`| `reference`, `public_token`                                                                      | SS's hourly expiry job fired. PPRC flags `expired`. |

All fields are **flat and top-level**. No `data` wrapper.

### Response contract

| PPRC response | Meaning | SS behaviour |
| ------------- | ------- | ------------ |
| 204 No Content | Processed or safely deduped. | Stop retrying. |
| 401            | Signature missing/invalid/stale. | Stop retrying. |
| 400            | Body not JSON, or both `reference` and `public_token` missing. | Stop retrying. |
| 404            | `.paid` for a reference PPRC doesn't know about. **Anomaly** — likely a lost settlement, logged `WARNING`. | Stop retrying. |
| 204 (second)   | `.failed` or `.expired` for an unknown reference. Treated as "nothing to do; don't want to be re-tried". | Stop retrying. |
| 5xx            | Settler threw; PPRC wants a retry. | Retry with backoff. |

### Idempotency

`CardPaymentSettler` locks the `card_checkouts` row with `lockForUpdate`
and checks `settled_at` before applying. A duplicate `.paid` returns 204
without touching the payable. A `.failed` arriving after `.paid` must not
demote the row — guarded by `! $fresh->isSettled() && $fresh->status !==
Paid`.

Both sides are expected to tolerate out-of-order delivery (`.failed`
arriving after `.paid` is a known race when the Paystack webhook is
slower than the return-page fetchCheckout).

---

## 5. Field-name discipline

**One name per concept across all three contracts.** The pre-convergence
drift (`partner_reference` vs `reference`, `amount` vs `amount_cents`)
cost us an entire deploy cycle. Keep this table honest:

| Concept                          | Wire name            | Appears in                   |
| -------------------------------- | -------------------- | ---------------------------- |
| PPRC's own unique reference      | `reference`          | checkout req/res, GET res, webhook body |
| SS's opaque checkout id          | `public_token`       | checkout response, webhook body _(see note below)_ |
| Amount in cents                  | `amount_cents`       | checkout req, GET res, webhook body |
| Paystack transaction reference   | `paystack_reference` | GET res, webhook body |
| When SS settled the card         | `paid_at`            | GET res, webhook body |
| When SS stops accepting payment  | `expires_at`         | checkout res, GET res |

**Never introduce a name with a different form in just one contract.**
If a new field is needed, add it to all three or clearly document that
it's one-way.

### Note on `public_token`

`public_token` is SS's receipt identifier and PPRC stores it on
`card_checkouts.public_token` for ops ("which Paystack transaction does
this row correspond to?"). It is **not** a lookup key on either side:
status GETs, webhook routing and reconcile all key on `reference`. The
column is nullable and **not uniquely indexed** on the PPRC side — if SS
ever omits the field from a 201 response (regressions have been seen),
the PPRC row still inserts cleanly with `public_token = NULL`. SS is
free to send the field or not; neither case breaks PPRC.

---

## 6. End-to-end example: one membership payment

1. **Member clicks Pay by card** on `/portal/dashboard`.
2. **PPRC POSTs** `/api/partner/v1/checkouts` with `reference=PPRC-MEM-250115-7f3a`,
   `purpose=membership`, `amount_cents=95000`, …
3. **SS returns 201** with `public_token=ssp_tok_01HPG`, `pay_url=https://…`,
   `expires_at=2026-01-16T09:12:04+02:00`.
4. **PPRC persists** a `card_checkouts` row and **303 redirects** the
   browser to `pay_url`.
5. **Member pays R950** with a Visa card on SS's pay page. Paystack
   confirms to SS within ~1 s.
6. **SS POSTs webhook** to `/webhooks/shootingsports`:
   `{"event":"partner_checkout.paid","reference":"PPRC-MEM-250115-7f3a","public_token":"ssp_tok_01HPG","amount_cents":95000,"paystack_reference":"ssp_card_01HPG…","paid_at":"2026-01-15T14:08:22+02:00"}`.
7. **PPRC verifies the signature**, locks the row, activates the
   `Membership`, stamps `MembershipPayment` as `Confirmed` with
   `provider=paystack` and `confirmed_at=paid_at`, writes the Paystack
   reference, and returns **204**.
8. **Member clicks "Back to PPRC"** on the SS receipt. Browser loads
   `/payments/card/return?reference=PPRC-MEM-250115-7f3a`. PPRC's
   `CardReturnController` calls `GET /api/partner/v1/checkouts/PPRC-MEM-250115-7f3a`
   as a safety-net. SS returns 200 `status=paid`. The settler sees
   `settled_at` is already set → `AlreadySettled`. The page renders
   "Payment received · R 950.00".

If step 6 never arrives, step 8's GET does the same work the webhook
would have. If step 8 happens before step 6, the webhook finds the row
already settled and returns 204. Both paths converge safely.

---

## 7. Changelog

- **2026-12-16** — Converged field names (`reference`, `amount_cents`,
  `email`). Flipped signature separator to `.`. GET path uses
  `{reference}` instead of `{public_token}?reference=…`. Dropped
  `publicToken` from the status DTO; added `expiresAt`. Error branches
  are now status-aware (409 vs 422). Webhook `.failed`/`.expired` on
  unknown reference returns 204 instead of 404.
- **2026-12-15** — First deploy. Signature separator was `\n` and field
  names were `partner_reference` / `amount` / `customer_email`. Every
  live webhook failed with 401; every create-checkout failed with 422.
  See commits `b412b88`..`170d7dd` for the recovery.

# Admin people desk

The member sidebar is now two items: **Actions** (the panel home) and **People**. Membership periods stay on their own resource, under Money, next to Payments.

No database migration. Lifecycle stage is derived from the columns that already exist.

## What moved

| Before | After |
|---|---|
| `/admin` Overview | `/admin` Actions. Overview is `/admin/overview`. |
| `/admin/members` | `/admin/people` (301) |
| `/admin/members/{id}` and `/edit` | `/admin/people/{id}` and `/edit` (301) |
| `/admin/onboarding` | `/admin/people?tab=onboarding` (301). The pipeline page is no longer in the sidebar. |
| Endorsements sidebar item | Hidden. The approval screen is still at `/admin/endorsement-requests`. Each person's Endorsements tab lists their requests. |
| Badges & endorsements | Club group. This is the badge catalogue, not a person's awards. Awards stay on the person. |
| SAPRF Shooters | Club group. This is the federation whitelist, not the member roster. |
| Memberships | Money group. It is the finance record of a period, not the place a person is edited. |

Matches, match credits, payments, reconciliation, email, announcements, and apparel runs are unchanged.

## Stage rules

Stored `members.lifecycle` is still `pending`, `active`, `expired`, or `resigned`. The People badge and tabs use this order:

1. Resigned — All tab only. Not lapsed.
2. Pending and `abandoned_at` set — Abandoned.
3. Latest non-cancelled membership is life (null end date, a "life" type, or an end date more than 50 years out) — Life. This wins over a near or past expiry.
4. Active and `expiry_date` is today through 30 days — Expiring.
5. Active — Active. A suspension stays on this stage and the badge says "suspended".
6. Expired and not life — Lapsed. The win-back widget is the last 90 days of this set.
7. Pending, not abandoned, membership application started — Onboarding.
8. Pending, not abandoned, no membership yet — Prospect.

An active member whose expiry date is already past stays Active until the nightly expiry command moves them to expired.

## Actions widgets

- Stuck in onboarding: application started, and `stage_entered_at` (or `created_at`) is older than 7 days.
- Expiring in 30 days: the Expiring stage.
- Expired in the last 90 days: lapsed, not life.
- Awaiting endorsement approval: a pending endorsement request.
- SAPRF: a number is on the member, `saprf_verified_at` is empty, and that number is not on the SAPRF whitelist.
- Proofs awaiting confirmation: membership payments in `submitted`. There is no stored "unmatched statement line"; that only exists inside a reconciliation run.

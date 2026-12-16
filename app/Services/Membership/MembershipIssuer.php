<?php

namespace App\Services\Membership;

use App\Enums\MembershipStatus;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\RenewalSource;
use App\Models\Member;
use App\Models\Membership;
use App\Models\MembershipPayment;
use App\Models\MembershipType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MembershipIssuer
{
    public function __construct(
        protected MembershipTypeService $typeService,
        protected PaymentReferenceGenerator $refGenerator,
    ) {}

    /**
     * Issue a membership for the given member + type. Enforces:
     *   - sub-member types must be linked to an adult member
     *   - max_per_parent caps (active or pending sub-memberships)
     *   - free_while_linked_adult_active ⇒ price_cents_snapshot 0 iff parent has an active membership
     *   - age rules on the chosen type
     *
     * Returns the new Membership. Does not create payments.
     *
     * $periodEnd overrides the type's own period calculation. It exists for
     * sub-members (juniors) whose period mirrors the parent's rather than
     * starting a fresh term of the type's duration.
     */
    public function issue(Member $member, MembershipType $type, ?Carbon $start = null, ?RenewalSource $source = null, ?Carbon $periodEnd = null): Membership
    {
        $start ??= Carbon::now();

        $this->assertAgeMatches($member, $type, $start);
        $this->assertSubMembershipRules($member, $type);

        // Dedupe guard: a member who clicks "Apply" or "Renew" more than once —
        // or who is nudged through a flow a second time — used to produce a
        // fresh Membership row every time, each with its own payment reference.
        // If a still-unpaid membership for this type already exists on this
        // member, return it instead of issuing a new one. The reference stays
        // stable, and the treasurer stops seeing three "No proof uploaded" rows
        // for the same person on the same day.
        $existing = $this->existingUnpaid($member, $type);
        if ($existing !== null) {
            return $existing;
        }

        $priceCents = $this->resolvePrice($member, $type);
        $periodEnd ??= $this->typeService->calculateExpiryDate($type, $start);

        $needsApproval = $type->requires_manual_approval;
        $status = $needsApproval
            ? ($priceCents > 0 ? MembershipStatus::PendingPayment : MembershipStatus::PendingApproval)
            : ($priceCents > 0 ? MembershipStatus::PendingPayment : MembershipStatus::Active);

        return DB::transaction(function () use ($member, $type, $start, $periodEnd, $priceCents, $status, $source) {
            $membership = Membership::create([
                'member_id' => $member->id,
                'membership_type_id' => $type->id,
                'period_start' => $start,
                'period_end' => $periodEnd,
                'status' => $status,
                'renewal_source' => $source,
                'price_cents_snapshot' => $priceCents,
                'membership_type_slug_snapshot' => $type->slug,
                'membership_type_name_snapshot' => $type->name,
            ]);

            // Choosing a membership is real progress, so the signup clock resets:
            // clear any abandonment (they're clearly back in the onboarding queue)
            // and the earlier "choose" nudge stamp, so the unpaid cohort starts
            // its own fresh 30-day clock rather than inheriting a spent reminder
            // and being archived without a payment nudge.
            if ($member->isAbandoned() || $member->signup_reminder_sent_at !== null) {
                $member->update([
                    'abandoned_at' => null,
                    'signup_reminder_sent_at' => null,
                ]);
            }

            if ($status === MembershipStatus::PendingPayment) {
                MembershipPayment::create([
                    'membership_id' => $membership->id,
                    'provider' => PaymentProvider::ManualEft->value,
                    'status' => PaymentStatus::Pending->value,
                    'amount_cents' => $priceCents,
                    'currency' => 'ZAR',
                    'reference' => $this->refGenerator->generate(),
                ]);
            }

            return $membership;
        });
    }

    /**
     * When a parent renews, auto-renew each linked sub-member whose type is
     * flagged free_while_linked_adult_active (juniors). Returns the created
     * membership rows.
     *
     * @return array<int, Membership>
     */
    public function autoRenewLinkedFreeSubMembers(Member $parent, Carbon $periodStart, Carbon $periodEnd): array
    {
        $created = [];

        foreach ($parent->subMembers as $sub) {
            $lastMembership = $sub->memberships()->latest('period_end')->first();
            $type = $lastMembership?->type
                ?? MembershipType::where('slug', 'junior')->first();

            if (! $type || ! $type->free_while_linked_adult_active) {
                continue;
            }

            if (! $type->satisfiesAge($sub->date_of_birth, $periodStart)) {
                continue;
            }

            $created[] = Membership::create([
                'member_id' => $sub->id,
                'membership_type_id' => $type->id,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'status' => MembershipStatus::Active,
                'price_cents_snapshot' => 0,
                'membership_type_slug_snapshot' => $type->slug,
                'membership_type_name_snapshot' => $type->name,
            ]);
        }

        return $created;
    }

    /**
     * A still-unpaid membership for this member and type, or null. Covers both
     * `pending_payment` and `pending_approval` — in both cases the person is
     * mid-flow, the treasurer has not been paid yet, and a second row would
     * only pile up another reference. The reused row has its stored type
     * snapshot refreshed so a type-rename does not leave stale text behind.
     */
    protected function existingUnpaid(Member $member, MembershipType $type): ?Membership
    {
        $match = $member->memberships()
            ->where('membership_type_id', $type->id)
            ->whereIn('status', [
                MembershipStatus::PendingPayment->value,
                MembershipStatus::PendingApproval->value,
            ])
            ->latest('id')
            ->first();

        if ($match === null) {
            return $match;
        }

        $refreshed = [];
        if ($match->membership_type_slug_snapshot !== $type->slug) {
            $refreshed['membership_type_slug_snapshot'] = $type->slug;
        }
        if ($match->membership_type_name_snapshot !== $type->name) {
            $refreshed['membership_type_name_snapshot'] = $type->name;
        }
        if ($refreshed !== []) {
            $match->update($refreshed);
        }

        return $match;
    }

    protected function assertAgeMatches(Member $member, MembershipType $type, Carbon $asOf): void
    {
        if (! $type->satisfiesAge($member->date_of_birth, $asOf)) {
            throw ValidationException::withMessages([
                'membership_type_id' => "{$member->fullName()} does not meet the age requirement for {$type->name}.",
            ]);
        }
    }

    public function assertSubMembershipRulesPublic(Member $member, MembershipType $type): void
    {
        $this->assertSubMembershipRules($member, $type);
    }

    protected function assertSubMembershipRules(Member $member, MembershipType $type): void
    {
        if (! $type->is_sub_membership) {
            return;
        }

        if (! $member->linked_adult_member_id) {
            throw ValidationException::withMessages([
                'linked_adult_member_id' => "{$type->name} memberships must be linked to an adult member.",
            ]);
        }

        $parent = $member->linkedAdult;
        if (! $parent) {
            throw ValidationException::withMessages([
                'linked_adult_member_id' => 'Linked adult member is missing.',
            ]);
        }

        if ($type->max_per_parent !== null) {
            $count = Membership::query()
                ->whereIn('status', [
                    MembershipStatus::Active->value,
                    MembershipStatus::PendingPayment->value,
                    MembershipStatus::PendingApproval->value,
                ])
                ->where('membership_type_id', $type->id)
                ->whereIn('member_id',
                    $parent->subMembers()->where('id', '!=', $member->id)->pluck('id')
                )->count();

            if ($count >= $type->max_per_parent) {
                throw ValidationException::withMessages([
                    'membership_type_id' => "{$parent->fullName()} already has the maximum of {$type->max_per_parent} {$type->name} sub-members.",
                ]);
            }
        }
    }

    protected function resolvePrice(Member $member, MembershipType $type): int
    {
        if ($type->is_sub_membership
            && $type->free_while_linked_adult_active
            && $member->linkedAdult?->hasActiveMembership()
        ) {
            return 0;
        }

        return (int) $type->price_cents;
    }
}

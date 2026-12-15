<?php

namespace App\Services\Membership;

use App\Models\Member;
use App\Models\MembershipType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class MembershipTypeService
{
    /**
     * Types shown on public registration / portal renewal.
     * Mirrors the WP SSMM getForRegistration(): active, show_on_registration,
     * excludes sub-memberships (juniors cannot self-register).
     *
     * Pass `$member` to filter age-gated types that the member's DOB can't
     * satisfy — e.g. Pensioner (at_least 65) is hidden from members whose
     * stored DOB puts them under 65, and from members with no DOB at all.
     * The old behaviour showed every age-gated type to every signup, which
     * is why "Pensioner" appeared in the picker for accounts that hadn't
     * even filled in a date of birth. Callers that pass null fall back to
     * the legacy "show everything on-registration" behaviour (used by the
     * brochure site where we don't know the viewer).
     *
     * @return Collection<int, MembershipType>
     */
    public function activeForRegistration(?Member $member = null): Collection
    {
        $types = MembershipType::query()
            ->where('is_active', true)
            ->where('show_on_registration', true)
            ->where('is_sub_membership', false)
            ->orderBy('sort_order')
            ->get();

        if ($member === null) {
            return $types;
        }

        return $types->filter(
            fn (MembershipType $type) => $type->satisfiesAge($member->date_of_birth)
        )->values();
    }

    /**
     * Whether any age-gated types were filtered out above because the member
     * has no DOB on file. Lets the picker surface a "add your DOB to see
     * more options" nudge next to the dropdown instead of silently hiding
     * options the member might otherwise expect.
     */
    public function hasAgeGatedTypesHiddenByMissingDob(?Member $member): bool
    {
        if ($member === null || $member->date_of_birth !== null) {
            return false;
        }

        return MembershipType::query()
            ->where('is_active', true)
            ->where('show_on_registration', true)
            ->where('is_sub_membership', false)
            ->where('has_age_requirement', true)
            ->exists();
    }

    /**
     * Compute the period end date for a membership type starting on $start.
     *
     * WP SSMM rule: duration_months == 0 means no expiry (e.g. honorary life member).
     * Otherwise end = start + N months - 1 day (so a 12-month membership
     * starting 1 Jan ends 31 Dec, not 1 Jan next year).
     */
    public function calculateExpiryDate(MembershipType $type, Carbon $start): ?Carbon
    {
        if ($type->duration_months <= 0) {
            return null;
        }

        return $start->copy()->addMonths($type->duration_months)->subDay();
    }
}
